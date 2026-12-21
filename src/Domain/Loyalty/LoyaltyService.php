<?php
declare(strict_types=1);

namespace App\Domain\Loyalty;

use App\Core\Database;
use App\Core\HttpException;

/**
 * Fidelización: puntos por pagos, visitas, renovaciones, referidos, cumpleaños y antigüedad; recompensas y cupones.
 * Cada beneficio entra al libro de puntos con un dedupe_key único: el mismo evento nunca otorga dos veces.
 * Trabaja con el id de empresa explícito porque también corre desde webhooks y tareas programadas.
 */
final class LoyaltyService
{
    public const DEFAULT_RULES = ['enabled' => false, 'points_per_100' => 5, 'visit_points' => 1, 'renewal_bonus' => 20, 'referral_points' => 100,
        'birthday_points' => 50, 'seniority' => [6 => 100, 12 => 250, 24 => 500], 'expiry_months' => 12];
    public const TYPES = ['payment' => 'Pago', 'visit' => 'Visita', 'renewal' => 'Renovación', 'referral' => 'Referido', 'birthday' => 'Cumpleaños',
        'seniority' => 'Antigüedad', 'bonus' => 'Bonificación', 'redeem' => 'Canje', 'refund' => 'Canje cancelado', 'reversal' => 'Pago reversado',
        'expire' => 'Vencimiento', 'adjust' => 'Ajuste'];

    public function __construct(private Database $db)
    {
    }

    // ---------- Reglas ----------

    public function rules(int $orgId): array
    {
        $s = json_decode((string) $this->db->value('SELECT settings FROM organizations WHERE id = ?', [$orgId]), true) ?: [];
        $r = array_merge(self::DEFAULT_RULES, array_intersect_key($s['loyalty'] ?? [], self::DEFAULT_RULES));
        $r['seniority'] = array_map('intval', (array) $r['seniority']);
        ksort($r['seniority']);
        return $r;
    }

    public function saveRules(int $orgId, array $d): void
    {
        $sen = [];
        foreach (preg_split('/[\s,;]+/', (string) ($d['seniority'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $pair) {
            if (!preg_match('/^(\d{1,3})\s*[:=]\s*(\d{1,6})$/', trim($pair), $m)) {
                throw new \DomainException('Escribe la antigüedad como meses:puntos separados por coma (por ejemplo 6:100, 12:250).');
            }
            $sen[(int) $m[1]] = (int) $m[2];
        }
        $int = fn (string $k, int $max) => max(0, min($max, (int) ($d[$k] ?? 0)));
        $r = ['enabled' => !empty($d['enabled']), 'points_per_100' => $int('points_per_100', 1000), 'visit_points' => $int('visit_points', 1000),
            'renewal_bonus' => $int('renewal_bonus', 100000), 'referral_points' => $int('referral_points', 100000), 'birthday_points' => $int('birthday_points', 100000),
            'seniority' => $sen, 'expiry_months' => $int('expiry_months', 120)];
        $s = json_decode((string) $this->db->value('SELECT settings FROM organizations WHERE id = ?', [$orgId]), true) ?: [];
        $old = $s['loyalty'] ?? null;
        $s['loyalty'] = $r;
        $this->db->update('organizations', ['settings' => json_encode($s), 'updated_at' => Database::now()], ['id' => $orgId]);
        app()->audit()->log('loyalty.rules_updated', 'organization', $orgId, $old, $r);
    }

    // ---------- Libro de puntos ----------

    public function balance(int $orgId, int $memberId): int
    {
        return (int) $this->db->value('SELECT COALESCE(SUM(points), 0) FROM loyalty_ledger WHERE organization_id = ? AND member_id = ?', [$orgId, $memberId]);
    }

    public function history(int $orgId, int $memberId, int $limit = 50): array
    {
        return $this->db->all('SELECT l.*, u.name AS user_name FROM loyalty_ledger l LEFT JOIN users u ON u.id = l.created_by
            WHERE l.organization_id = ? AND l.member_id = ? ORDER BY l.id DESC LIMIT ' . max(1, min(500, $limit)), [$orgId, $memberId]);
    }

    /** Registra un movimiento. Con dedupe repetido no hace nada. @return bool si se registró */
    private function post(int $orgId, int $memberId, int $points, string $type, ?string $dedupe, ?string $sourceType = null, ?int $sourceId = null, ?string $note = null): bool
    {
        if ($points === 0) {
            return false;
        }
        try {
            $this->db->insert('loyalty_ledger', ['organization_id' => $orgId, 'member_id' => $memberId, 'points' => $points, 'type' => $type, 'dedupe_key' => $dedupe,
                'source_type' => $sourceType, 'source_id' => $sourceId, 'note' => $note ? mb_substr($note, 0, 255) : null, 'created_by' => auth()->id(), 'created_at' => Database::now()]);
            return true;
        } catch (\PDOException $e) {
            if (str_contains($e->getMessage(), 'll_dedupe_unique')) {
                return false;
            }
            throw $e;
        }
    }

    /** Envuelve los ganchos automáticos: un error de fidelización nunca rompe un cobro ni una entrada. */
    private function safely(string $what, callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            app()->log("Fidelización ($what): " . $e->getMessage());
        }
    }

    // ---------- Ganar puntos (ganchos) ----------

    public function onPayment(int $orgId, int $memberId, int $paymentId, float $amount): void
    {
        $this->safely('pago', function () use ($orgId, $memberId, $paymentId, $amount) {
            $r = $this->rules($orgId);
            if (!$r['enabled']) {
                return;
            }
            $pts = (int) floor($amount / 100 * $r['points_per_100']);
            $this->post($orgId, $memberId, $pts, 'payment', "pay:$paymentId", 'payment', $paymentId, 'Pago de ' . money($amount));
            // Referido: el socio que lo recomendó gana puntos con su primer pago.
            $ref = $this->db->value('SELECT referred_by_member_id FROM members WHERE id = ? AND organization_id = ?', [$memberId, $orgId]);
            if ($ref && $r['referral_points'] > 0) {
                $name = (string) $this->db->value("SELECT CONCAT(first_name, ' ', last_name) FROM members WHERE id = ?", [$memberId]);
                $this->post($orgId, (int) $ref, $r['referral_points'], 'referral', "ref:$memberId", 'member', $memberId, "Recomendó a $name");
            }
        });
    }

    public function onSale(int $orgId, int $memberId, int $saleId, float $amount): void
    {
        $this->safely('venta', function () use ($orgId, $memberId, $saleId, $amount) {
            $r = $this->rules($orgId);
            if ($r['enabled']) {
                $this->post($orgId, $memberId, (int) floor($amount / 100 * $r['points_per_100']), 'payment', "sale:$saleId", 'sale', $saleId, 'Compra de ' . money($amount));
            }
        });
    }

    /** Pago reversado: se retiran los puntos que había dado (aunque el saldo quede negativo). */
    public function onReversal(int $orgId, int $paymentId): void
    {
        $this->safely('reverso', function () use ($orgId, $paymentId) {
            $e = $this->db->one("SELECT * FROM loyalty_ledger WHERE organization_id = ? AND dedupe_key = ?", [$orgId, "pay:$paymentId"]);
            if ($e) {
                $this->post($orgId, (int) $e['member_id'], -(int) $e['points'], 'reversal', "payrev:$paymentId", 'payment', $paymentId, 'Pago reversado');
            }
        });
    }

    public function onVisit(int $orgId, int $memberId, string $localDate): void
    {
        $this->safely('visita', function () use ($orgId, $memberId, $localDate) {
            $r = $this->rules($orgId);
            if ($r['enabled'] && $r['visit_points'] > 0) {
                $this->post($orgId, $memberId, $r['visit_points'], 'visit', "visit:$memberId:$localDate", null, null, 'Visita del ' . local_date($localDate));
            }
        });
    }

    /** Renovación: bono por cada renovación; las consecutivas (sin dejar vencer) suman el doble. */
    public function onRenewal(int $orgId, int $memberId, int $receivableId, bool $consecutive): void
    {
        $this->safely('renovación', function () use ($orgId, $memberId, $receivableId, $consecutive) {
            $r = $this->rules($orgId);
            if ($r['enabled'] && $r['renewal_bonus'] > 0) {
                $this->post($orgId, $memberId, $r['renewal_bonus'] * ($consecutive ? 2 : 1), 'renewal', "renew:$receivableId", 'receivable', $receivableId,
                    $consecutive ? 'Renovación a tiempo (bono doble)' : 'Renovación');
            }
        });
    }

    /** Tarea diaria: cumpleaños, reconocimientos por antigüedad y vencimiento de puntos sin actividad. @return int movimientos */
    public function daily(int $orgId): int
    {
        $r = $this->rules($orgId);
        if (!$r['enabled']) {
            return 0;
        }
        $tz = (string) $this->db->value('SELECT timezone FROM organizations WHERE id = ?', [$orgId]) ?: 'America/Mexico_City';
        $today = today_local($tz);
        $n = 0;
        if ($r['birthday_points'] > 0) {
            foreach ($this->db->all("SELECT id FROM members WHERE organization_id = ? AND status = 'active' AND birth_date IS NOT NULL AND MONTH(birth_date) = ? AND DAY(birth_date) = ?",
                [$orgId, (int) substr($today, 5, 2), (int) substr($today, 8, 2)]) as $m) {
                $n += (int) $this->post($orgId, (int) $m['id'], $r['birthday_points'], 'birthday', 'bday:' . $m['id'] . ':' . substr($today, 0, 4), null, null, '¡Feliz cumpleaños!');
            }
        }
        foreach ($r['seniority'] as $months => $pts) {
            if ($pts <= 0) {
                continue;
            }
            $date = (new \DateTimeImmutable($today))->modify("-$months months")->format('Y-m-d');
            foreach ($this->db->all("SELECT id FROM members WHERE organization_id = ? AND status = 'active' AND registered_on <= ?", [$orgId, $date]) as $m) {
                $label = $months % 12 === 0 ? ($months / 12) . ' año' . ($months > 12 ? 's' : '') : "$months meses";
                $n += (int) $this->post($orgId, (int) $m['id'], $pts, 'seniority', "sen:{$m['id']}:$months", null, null, "Reconocimiento: $label con nosotros");
            }
        }
        if ($r['expiry_months'] > 0) {
            $limit = gmdate('Y-m-d H:i:s', strtotime("-{$r['expiry_months']} months"));
            foreach ($this->db->all("SELECT member_id, SUM(points) AS bal, MAX(CASE WHEN points > 0 THEN created_at END) AS last_earn, MAX(id) AS last_id
                FROM loyalty_ledger WHERE organization_id = ? GROUP BY member_id HAVING bal > 0 AND last_earn < ?", [$orgId, $limit]) as $x) {
                $n += (int) $this->post($orgId, (int) $x['member_id'], -(int) $x['bal'], 'expire', "exp:{$x['member_id']}:{$x['last_id']}", null, null,
                    "Puntos vencidos por {$r['expiry_months']} meses sin actividad");
            }
        }
        return $n;
    }

    public function adjust(int $orgId, int $memberId, int $points, string $note): void
    {
        if (!can('loyalty.authorize')) {
            throw new HttpException(403, 'Ajustar puntos requiere permiso de autorizar.');
        }
        if ($points === 0 || trim($note) === '') {
            throw new \DomainException('Indica los puntos (positivos o negativos) y el motivo.');
        }
        $this->db->one('SELECT id FROM members WHERE id = ? AND organization_id = ?', [$memberId, $orgId]) ?? throw new HttpException(404);
        $this->post($orgId, $memberId, $points, $points > 0 ? 'bonus' : 'adjust', null, null, null, $note);
        app()->audit()->log('loyalty.adjusted', 'member', $memberId, null, ['points' => $points, 'note' => $note]);
    }

    // ---------- Recompensas ----------

    public function rewards(int $orgId, bool $onlyActive = false): array
    {
        return $this->db->all('SELECT r.*, (SELECT COUNT(*) FROM reward_redemptions x WHERE x.organization_id = r.organization_id AND x.reward_id = r.id AND x.status IN (\'issued\',\'used\')) AS redeemed
            FROM rewards r WHERE r.organization_id = ?' . ($onlyActive ? " AND r.status = 'active' AND (r.valid_until IS NULL OR r.valid_until >= CURDATE())" : '') . ' ORDER BY r.points_cost', [$orgId]);
    }

    public function saveReward(int $orgId, ?int $id, array $d): int
    {
        $row = ['name' => trim((string) $d['name']), 'description' => trim((string) ($d['description'] ?? '')) ?: null, 'points_cost' => (int) $d['points_cost'],
            'stock' => ($d['stock'] ?? '') === '' || $d['stock'] === null ? null : (int) $d['stock'], 'once_per_member' => !empty($d['once_per_member']) ? 1 : 0,
            'valid_until' => ($d['valid_until'] ?? '') ?: null, 'redeem_days' => max(1, (int) ($d['redeem_days'] ?? 30)),
            'status' => ($d['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active', 'updated_at' => Database::now()];
        if ($row['name'] === '' || $row['points_cost'] <= 0) {
            throw new \DomainException('Escribe el nombre de la recompensa y cuántos puntos cuesta.');
        }
        if ($id) {
            $this->db->one('SELECT id FROM rewards WHERE id = ? AND organization_id = ?', [$id, $orgId]) ?? throw new HttpException(404);
            $this->db->update('rewards', $row, ['id' => $id, 'organization_id' => $orgId]);
        } else {
            $id = $this->db->insert('rewards', $row + ['organization_id' => $orgId, 'created_at' => Database::now()]);
        }
        app()->audit()->log('loyalty.reward_saved', 'reward', $id, null, $row);
        return $id;
    }

    /**
     * Canjea puntos por una recompensa. Bloquea al socio para que dos canjes simultáneos no gasten los mismos puntos.
     * @return array{id:int, code:string}
     */
    public function redeem(int $orgId, int $memberId, int $rewardId): array
    {
        return $this->db->transaction(function () use ($orgId, $memberId, $rewardId) {
            $this->db->one('SELECT id FROM members WHERE id = ? AND organization_id = ? FOR UPDATE', [$memberId, $orgId]) ?? throw new HttpException(404);
            $rw = $this->db->one('SELECT * FROM rewards WHERE id = ? AND organization_id = ? FOR UPDATE', [$rewardId, $orgId]) ?? throw new HttpException(404);
            if ($rw['status'] !== 'active' || ($rw['valid_until'] && $rw['valid_until'] < today_local())) {
                throw new \DomainException('Esta recompensa ya no está disponible.');
            }
            if ($rw['stock'] !== null && (int) $this->db->value("SELECT COUNT(*) FROM reward_redemptions WHERE organization_id = ? AND reward_id = ? AND status IN ('issued','used')", [$orgId, $rewardId]) >= (int) $rw['stock']) {
                throw new \DomainException('Se agotó esta recompensa.');
            }
            $bal = $this->balance($orgId, $memberId);
            if ($bal < (int) $rw['points_cost']) {
                throw new \DomainException("Puntos insuficientes: tiene $bal y la recompensa cuesta {$rw['points_cost']}.");
            }
            $code = strtoupper(substr(bin2hex(random_bytes(6)), 0, 8));
            try {
                $id = $this->db->insert('reward_redemptions', ['organization_id' => $orgId, 'member_id' => $memberId, 'reward_id' => $rewardId, 'points' => $rw['points_cost'],
                    'code' => $code, 'status' => 'issued', 'expires_on' => (new \DateTimeImmutable(today_local()))->modify("+{$rw['redeem_days']} days")->format('Y-m-d'),
                    'issued_by' => auth()->id(), 'created_at' => Database::now(), 'once_marker' => (int) $rw['once_per_member'] ? $memberId : null]);
            } catch (\PDOException $e) {
                if (str_contains($e->getMessage(), 'rr_once_unique')) {
                    throw new \DomainException('Esta recompensa es de una sola vez y el socio ya la canjeó.');
                }
                throw $e;
            }
            $this->post($orgId, $memberId, -(int) $rw['points_cost'], 'redeem', "redeem:$id", 'reward_redemption', $id, 'Canje: ' . $rw['name']);
            app()->audit()->log('loyalty.redeemed', 'reward_redemption', $id, null, ['member' => $memberId, 'reward' => $rw['name'], 'points' => $rw['points_cost']]);
            return ['id' => $id, 'code' => $code];
        });
    }

    /** Entrega (marca usado) o cancela un canje; cancelar devuelve los puntos una sola vez. */
    public function closeRedemption(int $orgId, int $id, bool $use): void
    {
        $this->db->transaction(function () use ($orgId, $id, $use) {
            $x = $this->db->one('SELECT x.*, r.name FROM reward_redemptions x JOIN rewards r ON r.id = x.reward_id WHERE x.id = ? AND x.organization_id = ? FOR UPDATE', [$id, $orgId])
                ?? throw new HttpException(404);
            if ($x['status'] !== 'issued') {
                throw new \DomainException('Este canje ya se entregó o se canceló.');
            }
            if ($use) {
                $this->db->update('reward_redemptions', ['status' => 'used', 'used_at' => Database::now(), 'used_by' => auth()->id()], ['id' => $id]);
            } else {
                $this->db->update('reward_redemptions', ['status' => 'cancelled', 'used_at' => Database::now(), 'used_by' => auth()->id(), 'once_marker' => null], ['id' => $id]);
                $this->post($orgId, (int) $x['member_id'], (int) $x['points'], 'refund', "redeemref:$id", 'reward_redemption', $id, 'Canje cancelado: ' . $x['name']);
            }
            app()->audit()->log($use ? 'loyalty.redemption_used' : 'loyalty.redemption_cancelled', 'reward_redemption', $id, null, ['code' => $x['code']]);
        });
    }

    public function redemptions(int $orgId, ?int $memberId = null): array
    {
        return $this->db->all('SELECT x.*, r.name AS reward, CONCAT(m.first_name, \' \', m.last_name) AS member_name, m.member_number FROM reward_redemptions x
            JOIN rewards r ON r.id = x.reward_id JOIN members m ON m.id = x.member_id WHERE x.organization_id = ?' . ($memberId ? ' AND x.member_id = ' . (int) $memberId : '') .
            ' ORDER BY x.id DESC LIMIT 200', [$orgId]);
    }

    // ---------- Cupones ----------

    public function coupons(int $orgId): array
    {
        return $this->db->all('SELECT * FROM coupons WHERE organization_id = ? ORDER BY status, id DESC', [$orgId]);
    }

    public function saveCoupon(int $orgId, array $d): int
    {
        $code = strtoupper(trim((string) $d['code']));
        if (!preg_match('/^[A-Z0-9-]{3,30}$/', $code)) {
            throw new \DomainException('El código del cupón lleva de 3 a 30 letras, números o guiones.');
        }
        if ($this->db->value('SELECT id FROM coupons WHERE organization_id = ? AND code = ?', [$orgId, $code])) {
            throw new \DomainException('Ya existe un cupón con ese código.');
        }
        $type = ($d['discount_type'] ?? 'amount') === 'percent' ? 'percent' : 'amount';
        $value = round((float) $d['value'], 2);
        if ($value <= 0 || ($type === 'percent' && $value > 100)) {
            throw new \DomainException('Valor de descuento inválido.');
        }
        $id = $this->db->insert('coupons', ['organization_id' => $orgId, 'code' => $code, 'description' => trim((string) ($d['description'] ?? '')) ?: null,
            'discount_type' => $type, 'value' => $value, 'applies_to' => 'pos', 'max_uses' => ($d['max_uses'] ?? '') === '' ? null : max(1, (int) $d['max_uses']),
            'per_member' => max(1, (int) ($d['per_member'] ?? 1)), 'valid_from' => ($d['valid_from'] ?? '') ?: null, 'valid_until' => ($d['valid_until'] ?? '') ?: null,
            'status' => 'active', 'created_by' => auth()->id(), 'created_at' => Database::now()]);
        app()->audit()->log('loyalty.coupon_created', 'coupon', $id, null, ['code' => $code, 'type' => $type, 'value' => $value]);
        return $id;
    }

    public function toggleCoupon(int $orgId, int $id): void
    {
        $c = $this->db->one('SELECT * FROM coupons WHERE id = ? AND organization_id = ?', [$id, $orgId]) ?? throw new HttpException(404);
        $this->db->update('coupons', ['status' => $c['status'] === 'active' ? 'inactive' : 'active'], ['id' => $id]);
    }

    /**
     * Valida y aplica un cupón dentro de la transacción de la venta (bloquea el cupón: los usos no se rebasan).
     * @return array{coupon_id:int, discount:float}
     */
    public function applyCoupon(int $orgId, string $code, ?int $memberId, float $subtotal): array
    {
        $c = $this->db->one('SELECT * FROM coupons WHERE organization_id = ? AND code = ? FOR UPDATE', [$orgId, strtoupper(trim($code))])
            ?? throw new \DomainException('El cupón no existe.');
        $today = today_local();
        if ($c['status'] !== 'active' || ($c['valid_from'] && $c['valid_from'] > $today) || ($c['valid_until'] && $c['valid_until'] < $today)) {
            throw new \DomainException('El cupón no está vigente.');
        }
        if ($c['max_uses'] !== null && (int) $c['uses'] >= (int) $c['max_uses']) {
            throw new \DomainException('El cupón ya se usó el máximo de veces.');
        }
        if ($memberId && (int) $this->db->value('SELECT COUNT(*) FROM coupon_uses WHERE organization_id = ? AND coupon_id = ? AND member_id = ?', [$orgId, $c['id'], $memberId]) >= (int) $c['per_member']) {
            throw new \DomainException('Este socio ya usó el cupón.');
        }
        $discount = $c['discount_type'] === 'percent' ? round($subtotal * (float) $c['value'] / 100, 2) : min($subtotal, (float) $c['value']);
        $this->db->update('coupons', ['uses' => (int) $c['uses'] + 1], ['id' => $c['id']]);
        return ['coupon_id' => (int) $c['id'], 'discount' => $discount, 'member_id' => $memberId];
    }

    public function recordCouponUse(int $orgId, int $couponId, ?int $memberId, int $saleId, float $discount): void
    {
        $this->db->insert('coupon_uses', ['organization_id' => $orgId, 'coupon_id' => $couponId, 'member_id' => $memberId, 'sale_id' => $saleId,
            'discount' => $discount, 'created_by' => auth()->id(), 'created_at' => Database::now()]);
    }
}
