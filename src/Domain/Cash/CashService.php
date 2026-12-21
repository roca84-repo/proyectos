<?php
declare(strict_types=1);

namespace App\Domain\Cash;

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\Tenancy\Sequence;
use App\Domain\Tenancy\TenantDb;

/**
 * Caja por sucursal: apertura con fondo, movimientos, arqueos y cierre (corte).
 * - Todos los cobros y egresos en efectivo quedan dentro de un turno abierto.
 * - El corte separa efectivo, transferencias, tarjeta y terminal.
 * - Un corte cerrado no se modifica (aplicación + trigger de base de datos).
 */
final class CashService
{
    public const KINDS = ['cash' => 'Efectivo', 'transfer' => 'Transferencia', 'card' => 'Tarjeta', 'terminal' => 'Terminal bancaria', 'other' => 'Otro'];

    public function __construct(private Database $db, private TenantDb $t, private Sequence $seq)
    {
    }

    public function registers(?int $branchId = null): array
    {
        $sql = "SELECT cr.*, b.name AS branch_name, cs.id AS open_session_id, cs.folio AS open_folio, cs.opened_at, u.name AS opened_by_name
                FROM cash_registers cr JOIN branches b ON b.id = cr.branch_id
                LEFT JOIN cash_sessions cs ON cs.cash_register_id = cr.id AND cs.status = 'open' LEFT JOIN users u ON u.id = cs.opened_by
                WHERE cr.organization_id = :org AND cr.is_active = 1";
        $p = [];
        if ($branchId) {
            $sql .= ' AND cr.branch_id = :b';
            $p['b'] = $branchId;
        }
        return $this->t->all($sql . ' ORDER BY b.name, cr.name', $p);
    }

    /** Turno abierto de la sucursal activa (o null). */
    public function openSession(): ?array
    {
        $branch = tenant()->branchId();
        return $branch ? $this->t->one("SELECT cs.*, cr.name AS register_name FROM cash_sessions cs JOIN cash_registers cr ON cr.id = cs.cash_register_id
            WHERE cs.organization_id = :org AND cs.branch_id = :b AND cs.status = 'open' ORDER BY cs.id LIMIT 1", ['b' => $branch]) : null;
    }

    public function requireOpenSession(): array
    {
        $s = $this->openSession();
        if (!$s) {
            throw new \DomainException('No hay caja abierta en esta sucursal. Abre la caja antes de cobrar.');
        }
        // Bloqueo compartido: un cierre simultáneo espera a que termine este movimiento.
        $this->t->one('SELECT id FROM cash_sessions WHERE id = :id AND organization_id = :org LOCK IN SHARE MODE', ['id' => $s['id']]);
        return $s;
    }

    public function open(int $registerId, float $amount): int
    {
        $reg = $this->t->findOrFail('cash_registers', $registerId);
        tenant()->assertBranch((int) $reg['branch_id']);
        if ($amount < 0) {
            throw new \DomainException('El fondo inicial no puede ser negativo.');
        }
        try {
            return $this->db->transaction(function () use ($reg, $amount) {
                $id = $this->t->insert('cash_sessions', [
                    'cash_register_id' => $reg['id'], 'branch_id' => $reg['branch_id'], 'folio' => $this->seq->folio(tenant()->id(), 'cash_session', 'CT'),
                    'opened_by' => auth()->id(), 'opened_at' => Database::now(), 'opening_amount' => round($amount, 2), 'status' => 'open',
                ]);
                if ($amount > 0) {
                    $this->record($id, 'opening', 'cash', $amount, 'Fondo inicial');
                }
                app()->audit()->log('cash.opened', 'cash_session', $id, null, ['register' => $reg['name'], 'opening' => $amount]);
                return $id;
            });
        } catch (\PDOException $e) {
            if (str_contains($e->getMessage(), 'cs_one_open')) {
                throw new \DomainException('Esta caja ya tiene un turno abierto.');
            }
            throw $e;
        }
    }

    /** Movimiento de caja (los cobros y egresos llegan aquí desde sus servicios). */
    public function record(int $sessionId, string $type, string $kind, float $amount, string $description, ?int $paymentId = null, ?int $expenseId = null,
        ?int $saleId = null, ?int $saleReturnId = null): void
    {
        $s = $this->t->one('SELECT status FROM cash_sessions WHERE id = :id AND organization_id = :org', ['id' => $sessionId]) ?? throw new HttpException(404);
        if ($s['status'] !== 'open') {
            throw new \DomainException('El corte ya está cerrado; no admite movimientos.');
        }
        $this->t->insert('cash_movements', ['cash_session_id' => $sessionId, 'type' => $type, 'method_kind' => $kind, 'amount' => round($amount, 2),
            'description' => mb_substr($description, 0, 255), 'payment_id' => $paymentId, 'expense_id' => $expenseId, 'sale_id' => $saleId, 'sale_return_id' => $saleReturnId,
            'created_by' => auth()->id(), 'created_at' => Database::now()]);
    }

    /** Entradas, salidas y retiros manuales de efectivo. */
    public function manualMovement(string $type, float $amount, string $description): void
    {
        if (!in_array($type, ['income', 'withdrawal'], true) || $amount <= 0) {
            throw new \DomainException('Movimiento inválido.');
        }
        $this->db->transaction(function () use ($type, $amount, $description) {
            $s = $this->requireOpenSession();
            if ($type === 'withdrawal' && $amount > $this->totals((int) $s['id'])['expected_cash']) {
                throw new \DomainException('No hay suficiente efectivo en caja para ese retiro.');
            }
            $this->record((int) $s['id'], $type, 'cash', $type === 'withdrawal' ? -$amount : $amount, $description);
            app()->audit()->log('cash.' . $type, 'cash_session', $s['id'], null, ['amount' => $amount, 'description' => $description]);
        });
    }

    public function totals(int $sessionId): array
    {
        $s = $this->t->findOrFail('cash_sessions', $sessionId);
        $byKind = array_fill_keys(array_keys(self::KINDS), 0.0);
        $byType = [];
        foreach ($this->t->all('SELECT type, method_kind, SUM(amount) total FROM cash_movements WHERE organization_id = :org AND cash_session_id = :s GROUP BY type, method_kind', ['s' => $sessionId]) as $r) {
            $byKind[$r['method_kind']] = round($byKind[$r['method_kind']] + (float) $r['total'], 2);
            $byType[$r['type']][$r['method_kind']] = (float) $r['total'];
        }
        return ['by_kind' => $byKind, 'by_type' => $byType, 'expected_cash' => round($byKind['cash'], 2), 'opening' => (float) $s['opening_amount']];
    }

    /** Arqueo intermedio: compara lo contado con lo esperado sin cerrar el turno. */
    public function count(float $counted, ?string $notes): array
    {
        $s = $this->requireOpenSession();
        $expected = $this->totals((int) $s['id'])['expected_cash'];
        $diff = round($counted - $expected, 2);
        $this->t->insert('cash_counts', ['cash_session_id' => $s['id'], 'expected' => $expected, 'counted' => round($counted, 2),
            'difference' => $diff, 'notes' => $notes, 'created_by' => auth()->id(), 'created_at' => Database::now()]);
        app()->audit()->log('cash.counted', 'cash_session', $s['id'], null, ['expected' => $expected, 'counted' => $counted, 'difference' => $diff]);
        return ['expected' => $expected, 'difference' => $diff];
    }

    public function close(int $sessionId, float $counted, ?string $notes): array
    {
        return $this->db->transaction(function () use ($sessionId, $counted, $notes) {
            $s = $this->t->one('SELECT * FROM cash_sessions WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $sessionId]) ?? throw new HttpException(404);
            tenant()->assertBranch((int) $s['branch_id']);
            if ($s['status'] !== 'open') {
                throw new \DomainException('Este corte ya está cerrado y no se puede modificar.');
            }
            if ((int) $s['opened_by'] !== auth()->id() && !can('cash.authorize')) {
                throw new HttpException(403, 'Solo quien abrió la caja o un supervisor puede cerrarla.');
            }
            $tot = $this->totals($sessionId);
            $diff = round($counted - $tot['expected_cash'], 2);
            $this->t->update('cash_sessions', ['status' => 'closed', 'closed_by' => auth()->id(), 'closed_at' => Database::now(),
                'expected_cash' => $tot['expected_cash'], 'counted_cash' => round($counted, 2), 'difference' => $diff,
                'totals' => json_encode($tot), 'notes' => $notes], ['id' => $sessionId]);
            app()->audit()->log('cash.closed', 'cash_session', $sessionId, null, ['expected' => $tot['expected_cash'], 'counted' => $counted, 'difference' => $diff]);
            return ['expected' => $tot['expected_cash'], 'difference' => $diff];
        });
    }

    public function session(int $id): array
    {
        $s = $this->t->one('SELECT cs.*, cr.name AS register_name, b.name AS branch_name, uo.name AS opened_by_name, uc.name AS closed_by_name
            FROM cash_sessions cs JOIN cash_registers cr ON cr.id = cs.cash_register_id JOIN branches b ON b.id = cs.branch_id
            JOIN users uo ON uo.id = cs.opened_by LEFT JOIN users uc ON uc.id = cs.closed_by
            WHERE cs.id = :id AND cs.organization_id = :org', ['id' => $id]) ?? throw new HttpException(404);
        $s['movements'] = $this->t->all('SELECT cm.*, u.name AS user_name, p.folio AS payment_folio FROM cash_movements cm JOIN users u ON u.id = cm.created_by
            LEFT JOIN payments p ON p.id = cm.payment_id WHERE cm.organization_id = :org AND cm.cash_session_id = :s ORDER BY cm.id', ['s' => $id]);
        $s['counts'] = $this->t->all('SELECT cc.*, u.name AS user_name FROM cash_counts cc JOIN users u ON u.id = cc.created_by
            WHERE cc.organization_id = :org AND cc.cash_session_id = :s ORDER BY cc.id', ['s' => $id]);
        $s['live'] = $this->totals($id);
        return $s;
    }

    public function sessions(array $f): array
    {
        $sql = 'SELECT cs.*, cr.name AS register_name, b.name AS branch_name, uo.name AS opened_by_name, uc.name AS closed_by_name
                FROM cash_sessions cs JOIN cash_registers cr ON cr.id = cs.cash_register_id JOIN branches b ON b.id = cs.branch_id
                JOIN users uo ON uo.id = cs.opened_by LEFT JOIN users uc ON uc.id = cs.closed_by WHERE cs.organization_id = :org';
        $p = [];
        if (!tenant()->hasAllBranches()) {
            $sql .= ' AND cs.branch_id IN (' . (implode(',', array_map('intval', tenant()->allowedBranchIds())) ?: '0') . ')';
        }
        if (!empty($f['branch_id'])) {
            $sql .= ' AND cs.branch_id = :b';
            $p['b'] = (int) $f['branch_id'];
        }
        if (!empty($f['from'])) {
            $sql .= ' AND cs.opened_at >= :from';
            $p['from'] = $f['from'] . ' 00:00:00';
        }
        if (!empty($f['to'])) {
            $sql .= ' AND cs.opened_at <= :to';
            $p['to'] = $f['to'] . ' 23:59:59';
        }
        return $this->t->all($sql . ' ORDER BY cs.id DESC LIMIT 200', $p);
    }

    // ---------- Egresos ----------

    public function createExpense(array $d, ?array $file): int
    {
        tenant()->assertBranch((int) tenant()->branchId());
        $this->t->findOrFail('expense_categories', (int) $d['expense_category_id']);
        if (!empty($d['supplier_id'])) {
            $this->t->findOrFail('suppliers', (int) $d['supplier_id']);
        }
        return $this->db->transaction(function () use ($d, $file) {
            $session = null;
            if ($d['method_kind'] === 'cash' && !empty($d['from_cash'])) {
                $session = $this->requireOpenSession();
                if ((float) $d['amount'] > $this->totals((int) $session['id'])['expected_cash']) {
                    throw new \DomainException('No hay suficiente efectivo en caja para este egreso.');
                }
            }
            $receipt = null;
            if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $receipt = app()->make(\App\Domain\Members\MemberService::class)->storeUpload($file,
                    ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'application/xml' => 'xml', 'text/xml' => 'xml'], 5120, 'receipts')['path'];
            }
            $id = $this->t->insert('expenses', [
                'branch_id' => (int) tenant()->branchId(), 'expense_category_id' => (int) $d['expense_category_id'], 'supplier_id' => $d['supplier_id'] ?: null,
                'concept' => $d['concept'], 'amount' => round((float) $d['amount'], 2), 'expense_date' => $d['expense_date'],
                'method_kind' => $d['method_kind'], 'cash_session_id' => $session['id'] ?? null, 'receipt_path' => $receipt,
                'status' => 'active', 'created_by' => auth()->id(), 'created_at' => Database::now(),
            ]);
            if ($session) {
                $this->record((int) $session['id'], 'expense', 'cash', -(float) $d['amount'], 'Egreso: ' . $d['concept'], expenseId: $id);
            }
            app()->audit()->log('expense.created', 'expense', $id, null, $d);
            return $id;
        });
    }

    public function cancelExpense(int $id, string $reason): void
    {
        $this->db->transaction(function () use ($id, $reason) {
            $e = $this->t->one('SELECT * FROM expenses WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $id]) ?? throw new HttpException(404);
            if ($e['status'] === 'cancelled') {
                return;
            }
            if ($e['cash_session_id']) {
                $s = $this->t->findOrFail('cash_sessions', (int) $e['cash_session_id']);
                if ($s['status'] === 'closed') {
                    throw new \DomainException('El egreso salió de un corte ya cerrado; no se puede cancelar. Registra una entrada de efectivo si se devolvió el dinero.');
                }
                $this->record((int) $s['id'], 'income', 'cash', (float) $e['amount'], 'Cancelación de egreso: ' . $e['concept'], expenseId: $id);
            }
            $this->t->update('expenses', ['status' => 'cancelled', 'cancelled_by' => auth()->id(), 'cancel_reason' => $reason], ['id' => $id]);
            app()->audit()->log('expense.cancelled', 'expense', $id, ['status' => 'active'], ['status' => 'cancelled', 'reason' => $reason]);
        });
    }
}
