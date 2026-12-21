<?php
declare(strict_types=1);

namespace App\Domain\Billing;

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\Cash\CashService;
use App\Domain\Tenancy\Sequence;
use App\Domain\Tenancy\TenantDb;

/**
 * Cuentas por cobrar y pagos.
 * - Un pago confirmado nunca se borra ni se edita: se cancela con un reverso autorizado.
 * - Idempotencia: la misma clave de pago (generada al abrir el formulario) no registra dos cobros.
 * - Pagos parciales: el saldo queda en la cuenta; el excedente queda como anticipo (saldo a favor).
 * - Una cuenta solo queda "pagada" cuando su saldo es cero (también lo exige la base de datos).
 */
final class BillingService
{
    public function __construct(private Database $db, private TenantDb $t, private Sequence $seq, private CashService $cash)
    {
    }

    public static function round(float $v): float
    {
        return round($v + 0.0, 2);
    }

    // ---------- Cuentas por cobrar ----------

    public function createReceivable(int $memberId, string $type, string $description, float $amount, float $discount = 0, ?string $discountReason = null, ?string $dueOn = null): int
    {
        $amount = self::round($amount);
        $discount = self::round($discount);
        if ($amount < 0 || $discount < 0 || $discount > $amount) {
            throw new \DomainException('Importe o descuento inválido.');
        }
        if ($discount > 0 && !can('discounts.authorize')) {
            throw new HttpException(403, 'No tienes permiso para autorizar descuentos.');
        }
        $total = self::round($amount - $discount);
        $id = $this->t->insert('receivables', [
            'branch_id' => (int) tenant()->branchId(), 'member_id' => $memberId,
            'folio' => $this->seq->folio(tenant()->id(), 'receivable', 'C'), 'concept_type' => $type, 'description' => mb_substr($description, 0, 255),
            'amount' => $amount, 'discount' => $discount, 'total' => $total, 'paid' => 0, 'balance' => $total,
            'status' => $total == 0.0 ? 'paid' : 'pending', 'due_on' => $dueOn ?? today_local(),
            'discount_authorized_by' => $discount > 0 ? auth()->id() : null, 'discount_reason' => $discount > 0 ? $discountReason : null,
            'created_by' => auth()->id(), 'created_at' => Database::now(), 'updated_at' => Database::now(),
        ]);
        app()->audit()->log($discount > 0 ? 'receivable.created_with_discount' : 'receivable.created', 'receivable', $id, null,
            ['member' => $memberId, 'amount' => $amount, 'discount' => $discount, 'reason' => $discountReason]);
        return $id;
    }

    public function cancelReceivable(int $id, string $reason): void
    {
        $this->db->transaction(function () use ($id, $reason) {
            $r = $this->t->one('SELECT * FROM receivables WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $id]) ?? throw new HttpException(404);
            if ((float) $r['paid'] > 0) {
                throw new \DomainException('La cuenta tiene pagos aplicados. Primero reversa los pagos.');
            }
            if ($r['status'] === 'cancelled') {
                return;
            }
            $this->t->update('receivables', ['status' => 'cancelled', 'cancelled_by' => auth()->id(), 'cancel_reason' => $reason, 'updated_at' => Database::now()], ['id' => $id]);
            app()->audit()->log('receivable.cancelled', 'receivable', $id, ['status' => $r['status']], ['status' => 'cancelled', 'reason' => $reason]);
        });
    }

    public function openReceivables(int $memberId): array
    {
        return $this->t->all("SELECT * FROM receivables WHERE organization_id = :org AND member_id = :m AND status IN ('pending','partial') ORDER BY due_on, id", ['m' => $memberId]);
    }

    public function memberBalance(int $memberId): array
    {
        $owed = (float) $this->t->value("SELECT COALESCE(SUM(balance), 0) FROM receivables WHERE organization_id = :org AND member_id = :m AND status IN ('pending','partial')", ['m' => $memberId]);
        $credit = (float) $this->t->value("SELECT COALESCE(SUM(amount - applied_amount), 0) FROM payments WHERE organization_id = :org AND member_id = :m AND status = 'confirmed'", ['m' => $memberId]);
        return ['owed' => self::round($owed), 'credit' => self::round($credit)];
    }

    // ---------- Pagos ----------

    /**
     * Registra un pago y lo aplica a las cuentas indicadas (o a las más antiguas).
     * @return array{payment_id:int, duplicate:bool}
     */
    public function pay(int $memberId, float $amount, int $methodId, ?string $reference, array $receivableIds, string $idempotencyKey, ?string $notes = null): array
    {
        $amount = self::round($amount);
        if ($amount <= 0) {
            throw new \DomainException('El importe debe ser mayor a cero.');
        }
        if (!preg_match('/^[A-Za-z0-9-]{16,64}$/', $idempotencyKey)) {
            throw new HttpException(422, 'Formulario de pago inválido; vuelve a abrirlo.');
        }
        // Idempotencia: un reenvío del mismo formulario regresa el pago ya registrado.
        $existing = $this->t->value('SELECT id FROM payments WHERE organization_id = :org AND idempotency_key = :k', ['k' => $idempotencyKey]);
        if ($existing) {
            return ['payment_id' => (int) $existing, 'duplicate' => true];
        }
        $method = $this->t->one('SELECT * FROM payment_methods WHERE id = :id AND organization_id = :org AND is_active = 1', ['id' => $methodId]) ?? throw new HttpException(422, 'Método de pago inválido.');
        if ($method['requires_reference'] && !$reference) {
            throw new \DomainException("El método «{$method['name']}» requiere referencia.");
        }
        try {
            return $this->db->transaction(function () use ($memberId, $amount, $method, $reference, $receivableIds, $idempotencyKey, $notes) {
                $member = $this->t->one('SELECT id, status FROM members WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $memberId]) ?? throw new HttpException(404);
                $session = $this->cash->requireOpenSession();
                $id = $this->t->insert('payments', [
                    'branch_id' => (int) $session['branch_id'], 'member_id' => $memberId, 'folio' => $this->seq->folio(tenant()->id(), 'payment', 'P'),
                    'paid_at' => Database::now(), 'amount' => $amount, 'applied_amount' => 0, 'payment_method_id' => $method['id'],
                    'method_kind' => $method['kind'], 'reference' => $reference, 'cash_session_id' => $session['id'], 'received_by' => auth()->id(),
                    'status' => 'confirmed', 'idempotency_key' => $idempotencyKey, 'notes' => $notes, 'created_at' => Database::now(),
                ]);
                $this->cash->record((int) $session['id'], 'payment', $method['kind'], $amount, 'Pago ' . $this->t->value('SELECT folio FROM payments WHERE id = :id AND organization_id = :org', ['id' => $id]), paymentId: $id);
                $applied = $this->applyFromPayment($id, $memberId, $receivableIds);
                app()->audit()->log('payment.created', 'payment', $id, null, ['member' => $memberId, 'amount' => $amount, 'method' => $method['name'],
                    'reference' => $reference, 'applied' => $applied, 'advance' => self::round($amount - $applied)]);
                // Regla obligatoria: al pagar se cancelan sus recordatorios de pago pendientes (y se confirma por WhatsApp).
                app()->make(\App\Domain\Messaging\MessageService::class)->onPayment(tenant()->id(), $memberId, $id);
                app()->make(\App\Domain\Loyalty\LoyaltyService::class)->onPayment(tenant()->id(), $memberId, $id, $amount);
                return ['payment_id' => $id, 'duplicate' => false];
            });
        } catch (\PDOException $e) {
            // Carrera entre dos envíos simultáneos con la misma clave: el índice único lo impide.
            if (str_contains($e->getMessage(), 'pay_idem_unique')) {
                return ['payment_id' => (int) $this->t->value('SELECT id FROM payments WHERE organization_id = :org AND idempotency_key = :k', ['k' => $idempotencyKey]), 'duplicate' => true];
            }
            throw $e;
        }
    }

    /**
     * Pago en línea confirmado por la pasarela: no pasa por la caja física (canal «online»).
     * Idempotente por la clave de la pasarela: un aviso repetido regresa el mismo pago.
     * @return array{payment_id:int, duplicate:bool}
     */
    public function payOnline(int $memberId, int $branchId, float $amount, int $methodId, string $reference, array $receivableIds, string $idempotencyKey, ?string $notes = null): array
    {
        $amount = self::round($amount);
        $existing = $this->t->value('SELECT id FROM payments WHERE organization_id = :org AND idempotency_key = :k', ['k' => $idempotencyKey]);
        if ($existing) {
            return ['payment_id' => (int) $existing, 'duplicate' => true];
        }
        return $this->db->transaction(function () use ($memberId, $branchId, $amount, $methodId, $reference, $receivableIds, $idempotencyKey, $notes) {
            $this->t->one('SELECT id FROM members WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $memberId]) ?? throw new HttpException(404);
            $method = $this->t->one('SELECT * FROM payment_methods WHERE id = :id AND organization_id = :org', ['id' => $methodId]) ?? throw new HttpException(422);
            $id = $this->t->insert('payments', [
                'branch_id' => $branchId, 'member_id' => $memberId, 'folio' => $this->seq->folio(tenant()->id(), 'payment', 'P'),
                'paid_at' => Database::now(), 'amount' => $amount, 'applied_amount' => 0, 'payment_method_id' => $method['id'],
                'method_kind' => $method['kind'], 'reference' => $reference, 'cash_session_id' => null, 'channel' => 'online', 'received_by' => auth()->id(),
                'status' => 'confirmed', 'idempotency_key' => $idempotencyKey, 'notes' => $notes, 'created_at' => Database::now(),
            ]);
            $applied = $this->applyFromPayment($id, $memberId, $receivableIds);
            app()->audit()->log('payment.created_online', 'payment', $id, null, ['member' => $memberId, 'amount' => $amount, 'method' => $method['name'],
                'reference' => $reference, 'applied' => $applied], origin: 'webhook');
            app()->make(\App\Domain\Loyalty\LoyaltyService::class)->onPayment(tenant()->id(), $memberId, $id, $amount);
            return ['payment_id' => $id, 'duplicate' => false];
        });
    }

    /** Aplica el remanente de un pago a cuentas abiertas del socio (primero las seleccionadas, luego las más antiguas). */
    private function applyFromPayment(int $paymentId, int $memberId, array $receivableIds): float
    {
        $p = $this->t->one('SELECT * FROM payments WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $paymentId]);
        $left = self::round((float) $p['amount'] - (float) $p['applied_amount']);
        $ids = array_values(array_unique(array_map('intval', $receivableIds)));
        $open = $this->t->all("SELECT * FROM receivables WHERE organization_id = :org AND member_id = :m AND status IN ('pending','partial') ORDER BY due_on, id FOR UPDATE", ['m' => $memberId]);
        foreach ($ids as $rid) {
            if (!in_array($rid, array_map('intval', array_column($open, 'id')), true)) {
                throw new HttpException(422, 'Una de las cuentas seleccionadas no pertenece al socio o ya está pagada.');
            }
        }
        usort($open, fn ($a, $b) => (in_array((int) $b['id'], $ids, true) <=> in_array((int) $a['id'], $ids, true)) ?: strcmp($a['due_on'] . sprintf('%012d', $a['id']), $b['due_on'] . sprintf('%012d', $b['id'])));
        $total = 0.0;
        foreach ($open as $r) {
            if ($left <= 0) {
                break;
            }
            $apply = self::round(min($left, (float) $r['balance']));
            if ($apply <= 0) {
                continue;
            }
            $paid = self::round((float) $r['paid'] + $apply);
            $balance = self::round((float) $r['total'] - $paid);
            $this->t->update('receivables', ['paid' => $paid, 'balance' => $balance, 'status' => $balance == 0.0 ? 'paid' : 'partial', 'updated_at' => Database::now()], ['id' => $r['id']]);
            $this->t->insert('payment_applications', ['payment_id' => $paymentId, 'receivable_id' => $r['id'], 'amount' => $apply, 'created_at' => Database::now()]);
            $left = self::round($left - $apply);
            $total = self::round($total + $apply);
        }
        $this->t->update('payments', ['applied_amount' => self::round((float) $p['applied_amount'] + $total)], ['id' => $paymentId]);
        return $total;
    }

    /** Usa los anticipos (saldo a favor) del socio para liquidar cuentas abiertas. */
    public function applyCredit(int $memberId): float
    {
        return $this->db->transaction(function () use ($memberId) {
            $this->t->one('SELECT id FROM members WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $memberId]) ?? throw new HttpException(404);
            $total = 0.0;
            foreach ($this->t->all("SELECT id FROM payments WHERE organization_id = :org AND member_id = :m AND status = 'confirmed' AND applied_amount < amount ORDER BY id", ['m' => $memberId]) as $p) {
                $total = self::round($total + $this->applyFromPayment((int) $p['id'], $memberId, []));
            }
            if ($total > 0) {
                app()->audit()->log('payment.credit_applied', 'member', $memberId, null, ['amount' => $total]);
            }
            return $total;
        });
    }

    /**
     * Reverso autorizado: el pago queda "reversed" (no se borra), las cuentas recuperan su saldo
     * y en la caja abierta se registra la salida.
     */
    public function reverse(int $paymentId, string $reason): void
    {
        if (!can('payments.authorize')) {
            app()->audit()->log('payment.reversal_denied', 'payment', $paymentId, null, ['reason' => $reason]);
            throw new HttpException(403, 'Solo un usuario con permiso de autorizar puede reversar pagos.');
        }
        $this->db->transaction(function () use ($paymentId, $reason) {
            $p = $this->t->one('SELECT * FROM payments WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $paymentId]) ?? throw new HttpException(404);
            if ($p['status'] === 'reversed') {
                throw new \DomainException('Este pago ya fue reversado.');
            }
            // Un pago en línea se devuelve en Mercado Pago: aquí solo se revierte la aplicación, sin tocar la caja física.
            $session = ($p['channel'] ?? 'desk') === 'online' ? null : $this->cash->requireOpenSession();
            foreach ($this->t->all('SELECT * FROM payment_applications WHERE organization_id = :org AND payment_id = :p', ['p' => $paymentId]) as $a) {
                $r = $this->t->one('SELECT * FROM receivables WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $a['receivable_id']]);
                $paid = self::round((float) $r['paid'] - (float) $a['amount']);
                $balance = self::round((float) $r['total'] - $paid);
                $status = $r['status'] === 'cancelled' ? 'cancelled' : ($paid == 0.0 ? 'pending' : 'partial');
                $this->t->update('receivables', ['paid' => $paid, 'balance' => $balance, 'status' => $status, 'updated_at' => Database::now()], ['id' => $r['id']]);
            }
            $this->t->update('payments', ['status' => 'reversed'], ['id' => $paymentId]);
            $this->t->insert('payment_reversals', ['payment_id' => $paymentId, 'reason' => $reason, 'requested_by' => auth()->id(),
                'authorized_by' => auth()->id(), 'cash_session_id' => $session['id'] ?? null, 'created_at' => Database::now()]);
            if ($session) {
                $this->cash->record((int) $session['id'], 'reversal', $p['method_kind'], -(float) $p['amount'], "Reverso del pago {$p['folio']}", paymentId: $paymentId);
            }
            app()->make(\App\Domain\Loyalty\LoyaltyService::class)->onReversal(tenant()->id(), $paymentId);
            app()->audit()->log('payment.reversed', 'payment', $paymentId, ['status' => 'confirmed'], ['status' => 'reversed', 'reason' => $reason, 'amount' => $p['amount']]);
        });
    }

    public function payment(int $id): array
    {
        $p = $this->t->one('SELECT p.*, pm.name AS method_name, u.name AS received_by_name, b.name AS branch_name,
                CONCAT(m.first_name, \' \', m.last_name) AS member_name, m.member_number, cs.folio AS session_folio
            FROM payments p JOIN payment_methods pm ON pm.id = p.payment_method_id JOIN users u ON u.id = p.received_by
            JOIN branches b ON b.id = p.branch_id JOIN members m ON m.id = p.member_id LEFT JOIN cash_sessions cs ON cs.id = p.cash_session_id
            WHERE p.id = :id AND p.organization_id = :org', ['id' => $id]) ?? throw new HttpException(404);
        $p['applications'] = $this->t->all('SELECT a.amount, r.folio, r.description, r.balance FROM payment_applications a JOIN receivables r ON r.id = a.receivable_id
            WHERE a.organization_id = :org AND a.payment_id = :p ORDER BY a.id', ['p' => $id]);
        $p['reversal'] = $this->t->one('SELECT pr.*, u.name AS authorized_name FROM payment_reversals pr JOIN users u ON u.id = pr.authorized_by
            WHERE pr.organization_id = :org AND pr.payment_id = :p', ['p' => $id]);
        return $p;
    }

    public function methods(bool $onlyActive = true): array
    {
        return $this->t->all('SELECT * FROM payment_methods WHERE organization_id = :org' . ($onlyActive ? ' AND is_active = 1' : '') . ' ORDER BY sort_order, name');
    }
}
