<?php
declare(strict_types=1);

namespace App\Domain\Memberships;

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\Billing\BillingService;
use App\Domain\Members\MemberService;
use App\Domain\Saas\PlanLimits;
use App\Domain\Tenancy\TenantDb;

/**
 * Planes de membresía y membresías de socios.
 * - El precio y las condiciones se copian a la membresía al venderla (plan_snapshot): cambiar el plan no altera ventas hechas.
 * - Cada venta, renovación o extensión crea un periodo en membership_periods, que nunca se edita.
 * - Estado de la membresía, estado de pago y derecho de acceso se calculan por separado.
 */
final class MembershipService
{
    public const TYPES = [
        'daily' => 'Diaria', 'weekly' => 'Semanal', 'biweekly' => 'Quincenal', 'monthly' => 'Mensual', 'quarterly' => 'Trimestral',
        'semiannual' => 'Semestral', 'annual' => 'Anual', 'visits' => 'Por visitas', 'sessions' => 'Por sesiones', 'custom' => 'Personalizada',
    ];

    public function __construct(
        private Database $db,
        private TenantDb $t,
        private BillingService $billing,
        private MemberService $members,
        private PlanLimits $limits,
    ) {
    }

    // ---------- Planes ----------

    public function plans(bool $onlyActive = false): array
    {
        return $this->t->all('SELECT p.*, (SELECT COUNT(*) FROM member_memberships mm WHERE mm.membership_plan_id = p.id AND mm.status IN (\'active\',\'frozen\')) AS active_count
            FROM membership_plans p WHERE p.organization_id = :org' . ($onlyActive ? " AND p.status = 'active'" : '') . ' ORDER BY p.status, p.price');
    }

    public function plan(int $id): array
    {
        $p = $this->t->findOrFail('membership_plans', $id);
        $p['branch_ids'] = array_map('intval', array_column($this->t->all('SELECT branch_id FROM membership_plan_branches WHERE organization_id = :org AND membership_plan_id = :p', ['p' => $id]), 'branch_id'));
        return $p;
    }

    public function savePlan(?int $id, array $d): int
    {
        return $this->db->transaction(function () use ($id, $d) {
            $row = [
                'name' => $d['name'], 'description' => $d['description'] ?? null, 'price' => number_format((float) $d['price'], 2, '.', ''),
                'duration_type' => $d['duration_type'], 'duration_days' => $d['duration_days'] ?: null,
                'access_limit' => $d['access_limit'] ?: null, 'session_limit' => $d['session_limit'] ?: null,
                'schedule_rules' => json_encode($d['schedule_rules'] ?? new \stdClass()), 'all_branches' => empty($d['branch_ids']) ? 1 : 0,
                'included_classes' => $d['included_classes'] ?? null,
                'freeze_policy' => json_encode($d['freeze_policy']), 'renewal_policy' => json_encode($d['renewal_policy']),
                'status' => $d['status'], 'online_sale' => !empty($d['online_sale']) ? 1 : 0, 'updated_at' => Database::now(),
            ];
            if ($id) {
                $old = $this->t->findOrFail('membership_plans', $id);
                $this->t->update('membership_plans', $row, ['id' => $id]);
                $this->t->delete('membership_plan_branches', ['membership_plan_id' => $id]);
                app()->audit()->log('membership_plan.updated', 'membership_plan', $id, array_intersect_key($old, $row), $row);
            } else {
                $id = $this->t->insert('membership_plans', $row + ['created_at' => Database::now()]);
                app()->audit()->log('membership_plan.created', 'membership_plan', $id, null, $row);
            }
            foreach (array_unique(array_map('intval', $d['branch_ids'] ?? [])) as $b) {
                $this->t->insert('membership_plan_branches', ['membership_plan_id' => $id, 'branch_id' => $b]);
            }
            return $id;
        });
    }

    /** Fecha final según el tipo de vigencia. null = sin vencimiento (paquetes de visitas sin caducidad). */
    public static function endDate(string $start, string $type, ?int $days): ?string
    {
        $s = new \DateTimeImmutable($start);
        $end = match ($type) {
            'daily' => $s,
            'weekly' => $s->modify('+6 days'),
            'biweekly' => $s->modify('+14 days'),
            'monthly' => $s->modify('+1 month')->modify('-1 day'),
            'quarterly' => $s->modify('+3 months')->modify('-1 day'),
            'semiannual' => $s->modify('+6 months')->modify('-1 day'),
            'annual' => $s->modify('+1 year')->modify('-1 day'),
            'visits', 'sessions', 'custom' => $days ? $s->modify('+' . ($days - 1) . ' days') : null,
        };
        return $end?->format('Y-m-d');
    }

    private function snapshot(array $plan): array
    {
        return [
            'id' => (int) $plan['id'], 'name' => $plan['name'], 'price' => $plan['price'], 'duration_type' => $plan['duration_type'],
            'duration_days' => $plan['duration_days'], 'access_limit' => $plan['access_limit'], 'session_limit' => $plan['session_limit'],
            'schedule_rules' => json_decode((string) $plan['schedule_rules'], true) ?: [], 'all_branches' => (int) $plan['all_branches'],
            'branch_ids' => $plan['branch_ids'], 'included_classes' => $plan['included_classes'],
            'freeze_policy' => json_decode((string) $plan['freeze_policy'], true) ?: [],
            'renewal_policy' => json_decode((string) $plan['renewal_policy'], true) ?: [],
        ];
    }

    // ---------- Membresías ----------

    public function forMember(int $memberId): array
    {
        return $this->t->all('SELECT mm.*, p.name AS plan_name FROM member_memberships mm JOIN membership_plans p ON p.id = mm.membership_plan_id
            WHERE mm.organization_id = :org AND mm.member_id = :m ORDER BY FIELD(mm.status, \'active\', \'frozen\', \'expired\', \'replaced\', \'cancelled\'), mm.id DESC', ['m' => $memberId]);
    }

    public function find(int $id): array
    {
        return $this->t->findOrFail('member_memberships', $id);
    }

    public function periods(int $membershipId): array
    {
        return $this->t->all('SELECT pr.*, r.folio, r.status AS receivable_status, r.balance FROM membership_periods pr
            LEFT JOIN receivables r ON r.id = pr.receivable_id WHERE pr.organization_id = :org AND pr.member_membership_id = :mm ORDER BY pr.id', ['mm' => $membershipId]);
    }

    /**
     * Vende una membresía: copia condiciones del plan, crea el cargo (cuenta por cobrar) y el primer periodo.
     * El cobro es una operación aparte (puede ser total, parcial o posterior).
     * @return array{membership_id:int, receivable_id:int}
     */
    public function sell(int $memberId, int $planId, string $startsOn, float $discount = 0, ?string $discountReason = null): array
    {
        $member = $this->members->find($memberId);
        if (in_array($member['status'], ['suspended', 'dropped'], true)) {
            throw new \DomainException('El socio está ' . label('member_status', $member['status']) . '; reactívalo antes de venderle una membresía.');
        }
        $plan = $this->plan($planId);
        if ($plan['status'] !== 'active') {
            throw new \DomainException('El plan no está activo.');
        }
        $branchId = (int) tenant()->branchId();
        $this->assertDiscount($discount, (float) $plan['price']);
        $create = function () use ($member, $plan, $startsOn, $discount, $discountReason, $branchId) {
            $snap = $this->snapshot($plan);
            $ends = self::endDate($startsOn, $plan['duration_type'], $plan['duration_days'] ? (int) $plan['duration_days'] : null);
            $id = $this->t->insert('member_memberships', [
                'member_id' => $member['id'], 'membership_plan_id' => $plan['id'], 'branch_id' => $branchId,
                'plan_snapshot' => json_encode($snap, JSON_UNESCAPED_UNICODE), 'status' => 'active', 'starts_on' => $startsOn, 'ends_on' => $ends,
                'access_limit' => $plan['access_limit'], 'session_limit' => $plan['session_limit'], 'created_by' => auth()->id(),
                'created_at' => Database::now(), 'updated_at' => Database::now(),
            ]);
            $rec = $this->billing->createReceivable((int) $member['id'], 'membership', "Membresía {$plan['name']} " . local_date($startsOn) . ($ends ? ' – ' . local_date($ends) : ''),
                (float) $plan['price'], $discount, $discountReason, $startsOn);
            $this->t->insert('membership_periods', ['member_membership_id' => $id, 'type' => 'initial', 'starts_on' => $startsOn, 'ends_on' => $ends,
                'price' => $plan['price'], 'receivable_id' => $rec, 'created_by' => auth()->id(), 'created_at' => Database::now()]);
            $this->members->recomputeStatus((int) $member['id']);
            app()->audit()->log('membership.sold', 'member_membership', $id, null,
                ['member' => $member['id'], 'plan' => $plan['name'], 'price' => $plan['price'], 'discount' => $discount, 'starts_on' => $startsOn, 'ends_on' => $ends]);
            return ['membership_id' => $id, 'receivable_id' => $rec];
        };
        // Límite del plan SaaS: cuenta socios activos; solo aplica si el socio no estaba activo.
        return $member['status'] === 'active' ? $this->db->transaction($create) : $this->limits->guard(tenant()->id(), 'max_members', $create);
    }

    /** Renovación (o renovación anticipada): nuevo periodo con el precio vigente del plan. */
    public function renew(int $membershipId, float $discount = 0, ?string $discountReason = null): int
    {
        return $this->db->transaction(function () use ($membershipId, $discount, $discountReason) {
            $mm = $this->t->one('SELECT * FROM member_memberships WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $membershipId]) ?? throw new HttpException(404);
            if (!in_array($mm['status'], ['active', 'expired'], true)) {
                throw new \DomainException('Solo se renuevan membresías activas o vencidas.');
            }
            $plan = $this->plan((int) $mm['membership_plan_id']);
            if ($plan['status'] !== 'active') {
                throw new \DomainException('El plan ya no está activo; usa «Cambiar plan».');
            }
            $this->assertDiscount($discount, (float) $plan['price']);
            $today = today_local();
            $early = $mm['status'] === 'active' && $mm['ends_on'] !== null && $mm['ends_on'] >= $today;
            $policy = json_decode((string) $plan['renewal_policy'], true) ?: [];
            if ($early && isset($policy['early_days']) && $mm['ends_on'] > (new \DateTimeImmutable($today))->modify('+' . (int) $policy['early_days'] . ' days')->format('Y-m-d')) {
                throw new \DomainException("Este plan permite renovar hasta {$policy['early_days']} días antes del vencimiento.");
            }
            $start = $early ? (new \DateTimeImmutable($mm['ends_on']))->modify('+1 day')->format('Y-m-d') : $today;
            $ends = self::endDate($start, $plan['duration_type'], $plan['duration_days'] ? (int) $plan['duration_days'] : null);
            $rec = $this->billing->createReceivable((int) $mm['member_id'], 'membership', 'Renovación ' . $plan['name'] . ' ' . local_date($start) . ($ends ? ' – ' . local_date($ends) : ''),
                (float) $plan['price'], $discount, $discountReason, $start);
            $this->t->insert('membership_periods', ['member_membership_id' => $membershipId, 'type' => $early ? 'early_renewal' : 'renewal',
                'starts_on' => $start, 'ends_on' => $ends, 'price' => $plan['price'], 'receivable_id' => $rec, 'created_by' => auth()->id(), 'created_at' => Database::now()]);
            $upd = ['ends_on' => $ends, 'status' => 'active', 'updated_at' => Database::now(), 'plan_snapshot' => json_encode($this->snapshot($plan), JSON_UNESCAPED_UNICODE)];
            if (!$early) {
                $upd += ['accesses_used' => 0, 'sessions_used' => 0];
            } elseif ($plan['access_limit'] || $plan['session_limit']) {
                // Paquetes por visitas/sesiones: la renovación suma el nuevo paquete.
                $upd += ['access_limit' => $plan['access_limit'] ? (int) $mm['access_limit'] + (int) $plan['access_limit'] : null,
                    'session_limit' => $plan['session_limit'] ? (int) $mm['session_limit'] + (int) $plan['session_limit'] : null];
            }
            if (!$early) {
                $upd += ['access_limit' => $plan['access_limit'], 'session_limit' => $plan['session_limit']];
            }
            $this->t->update('member_memberships', $upd, ['id' => $membershipId]);
            $this->members->recomputeStatus((int) $mm['member_id']);
            app()->make(\App\Domain\Loyalty\LoyaltyService::class)->onRenewal(tenant()->id(), (int) $mm['member_id'], $rec, $early);
            app()->audit()->log('membership.renewed', 'member_membership', $membershipId, ['ends_on' => $mm['ends_on'], 'status' => $mm['status']],
                ['ends_on' => $ends, 'early' => $early, 'price' => $plan['price'], 'discount' => $discount]);
            return $rec;
        });
    }

    /** Cambio de plan: la membresía actual queda como "replaced" (histórica) y se vende la nueva desde hoy. */
    public function changePlan(int $membershipId, int $newPlanId, float $discount = 0, ?string $reason = null): array
    {
        return $this->db->transaction(function () use ($membershipId, $newPlanId, $discount, $reason) {
            $mm = $this->t->one('SELECT * FROM member_memberships WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $membershipId]) ?? throw new HttpException(404);
            if (!in_array($mm['status'], ['active', 'expired', 'frozen'], true)) {
                throw new \DomainException('Esta membresía ya no admite cambios.');
            }
            if ((int) $mm['membership_plan_id'] === $newPlanId) {
                throw new \DomainException('Selecciona un plan distinto.');
            }
            $this->t->update('member_memberships', ['status' => 'replaced', 'updated_at' => Database::now()], ['id' => $membershipId]);
            $new = $this->sell((int) $mm['member_id'], $newPlanId, today_local(), $discount, $reason);
            $this->t->update('member_memberships', ['replaced_by_id' => $new['membership_id']], ['id' => $membershipId]);
            app()->audit()->log('membership.plan_changed', 'member_membership', $membershipId, ['plan_id' => $mm['membership_plan_id'], 'status' => $mm['status']],
                ['plan_id' => $newPlanId, 'new_membership' => $new['membership_id'], 'reason' => $reason]);
            return $new;
        });
    }

    public function freeze(int $membershipId, int $days, string $reason): void
    {
        $this->db->transaction(function () use ($membershipId, $days, $reason) {
            $mm = $this->t->one('SELECT * FROM member_memberships WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $membershipId]) ?? throw new HttpException(404);
            if ($mm['status'] !== 'active' || ($mm['ends_on'] !== null && $mm['ends_on'] < today_local())) {
                throw new \DomainException('Solo se congelan membresías activas y vigentes.');
            }
            $policy = (json_decode((string) $mm['plan_snapshot'], true) ?: [])['freeze_policy'] ?? [];
            if (empty($policy['allowed'])) {
                throw new \DomainException('El plan de esta membresía no permite congelamientos.');
            }
            $times = (int) $this->t->value('SELECT COUNT(*) FROM membership_freezes WHERE organization_id = :org AND member_membership_id = :mm', ['mm' => $membershipId]);
            if (!empty($policy['max_times']) && $times >= (int) $policy['max_times']) {
                throw new \DomainException("El plan permite congelar {$policy['max_times']} vez/veces por membresía.");
            }
            if (!empty($policy['max_days']) && $days > (int) $policy['max_days']) {
                throw new \DomainException("El plan permite congelar hasta {$policy['max_days']} días.");
            }
            $this->t->insert('membership_freezes', ['member_membership_id' => $membershipId, 'starts_on' => today_local(), 'planned_days' => $days,
                'reason' => $reason, 'created_by' => auth()->id(), 'created_at' => Database::now()]);
            $this->t->update('member_memberships', ['status' => 'frozen', 'updated_at' => Database::now()], ['id' => $membershipId]);
            app()->audit()->log('membership.frozen', 'member_membership', $membershipId, ['status' => 'active'], ['status' => 'frozen', 'days' => $days, 'reason' => $reason]);
        });
    }

    /** Reactivación tras congelamiento: la vigencia se extiende por los días congelados (nuevo periodo). */
    public function unfreeze(int $membershipId, ?string $onDate = null): void
    {
        $this->db->transaction(function () use ($membershipId, $onDate) {
            $mm = $this->t->one('SELECT * FROM member_memberships WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $membershipId]) ?? throw new HttpException(404);
            if ($mm['status'] !== 'frozen') {
                throw new \DomainException('La membresía no está congelada.');
            }
            $fr = $this->t->one('SELECT * FROM membership_freezes WHERE organization_id = :org AND member_membership_id = :mm AND ended_on IS NULL ORDER BY id DESC LIMIT 1', ['mm' => $membershipId]);
            $end = $onDate ?? today_local();
            $days = max(0, min((int) $fr['planned_days'], (int) (new \DateTimeImmutable($fr['starts_on']))->diff(new \DateTimeImmutable($end))->days));
            $this->t->update('membership_freezes', ['ended_on' => $end, 'days_used' => $days], ['id' => $fr['id']]);
            $newEnd = $mm['ends_on'] ? (new \DateTimeImmutable($mm['ends_on']))->modify("+$days days")->format('Y-m-d') : null;
            if ($days > 0) {
                $this->t->insert('membership_periods', ['member_membership_id' => $membershipId, 'type' => 'freeze_extension',
                    'starts_on' => $mm['ends_on'] ? (new \DateTimeImmutable($mm['ends_on']))->modify('+1 day')->format('Y-m-d') : $end,
                    'ends_on' => $newEnd, 'price' => 0, 'notes' => "Extensión por $days día(s) de congelamiento", 'created_by' => auth()->id() ?? (int) $mm['created_by'], 'created_at' => Database::now()]);
            }
            $this->t->update('member_memberships', ['status' => 'active', 'ends_on' => $newEnd, 'updated_at' => Database::now()], ['id' => $membershipId]);
            app()->audit()->log('membership.unfrozen', 'member_membership', $membershipId, ['status' => 'frozen', 'ends_on' => $mm['ends_on']],
                ['status' => 'active', 'ends_on' => $newEnd, 'days' => $days]);
        });
    }

    public function cancel(int $membershipId, string $reason, bool $cancelPendingCharges): void
    {
        $this->db->transaction(function () use ($membershipId, $reason, $cancelPendingCharges) {
            $mm = $this->t->one('SELECT * FROM member_memberships WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $membershipId]) ?? throw new HttpException(404);
            if (in_array($mm['status'], ['cancelled', 'replaced'], true)) {
                throw new \DomainException('La membresía ya no está vigente.');
            }
            $this->t->update('member_memberships', ['status' => 'cancelled', 'cancelled_at' => Database::now(), 'cancel_reason' => $reason, 'updated_at' => Database::now()], ['id' => $membershipId]);
            if ($cancelPendingCharges) {
                foreach ($this->t->all("SELECT r.id FROM membership_periods p JOIN receivables r ON r.id = p.receivable_id
                    WHERE p.organization_id = :org AND p.member_membership_id = :mm AND r.status = 'pending'", ['mm' => $membershipId]) as $r) {
                    $this->billing->cancelReceivable((int) $r['id'], 'Cancelación de membresía: ' . $reason);
                }
            }
            $this->members->recomputeStatus((int) $mm['member_id']);
            app()->audit()->log('membership.cancelled', 'member_membership', $membershipId, ['status' => $mm['status']], ['status' => 'cancelled', 'reason' => $reason]);
        });
    }

    private function assertDiscount(float $discount, float $price): void
    {
        if ($discount < 0 || $discount > $price) {
            throw new \DomainException('El descuento no puede ser negativo ni mayor al precio.');
        }
        if ($discount > 0 && !can('discounts.authorize')) {
            app()->audit()->log('discount.denied', null, null, null, ['discount' => $discount]);
            throw new HttpException(403, 'No tienes permiso para autorizar descuentos.');
        }
    }

    // ---------- Derecho de acceso (estado, pago y acceso son cosas distintas) ----------

    /**
     * @return array{color:string, label:string, reasons:string[], membership:?array}
     * verde = acceso autorizado, rojo = rechazado, amarillo = requiere revisión.
     */
    public function accessRight(int $memberId, int $branchId, ?\DateTimeImmutable $at = null): array
    {
        $member = $this->members->find($memberId);
        $now = $at ?? new \DateTimeImmutable('now', new \DateTimeZone(tenant()->organization()['timezone']));
        $today = $now->format('Y-m-d');
        if (in_array($member['status'], ['suspended', 'dropped', 'inactive'], true)) {
            return ['color' => 'red', 'label' => 'Acceso rechazado', 'reasons' => ['Socio ' . mb_strtolower(label('member_status', $member['status']))], 'membership' => null];
        }
        $candidates = $this->t->all("SELECT * FROM member_memberships WHERE organization_id = :org AND member_id = :m AND status IN ('active','frozen') ORDER BY ends_on DESC", ['m' => $memberId]);
        $reasons = [];
        foreach ($candidates as $mm) {
            $snap = json_decode((string) $mm['plan_snapshot'], true) ?: [];
            if ($mm['status'] === 'frozen') { $reasons[] = 'Membresía congelada'; continue; }
            if ($mm['starts_on'] > $today) { $reasons[] = 'La membresía inicia el ' . local_date($mm['starts_on']); continue; }
            if ($mm['ends_on'] !== null && $mm['ends_on'] < $today) { $reasons[] = 'Membresía vencida el ' . local_date($mm['ends_on']); continue; }
            if (empty($snap['all_branches']) && !in_array($branchId, array_map('intval', $snap['branch_ids'] ?? []), true)) { $reasons[] = 'Su plan no incluye esta sucursal'; continue; }
            if ($mm['access_limit'] !== null && (int) $mm['accesses_used'] >= (int) $mm['access_limit']) { $reasons[] = 'Sin visitas disponibles'; continue; }
            $rules = $snap['schedule_rules'] ?? [];
            if (!empty($rules['days']) && !in_array(strtolower($now->format('D')), $rules['days'], true)) { $reasons[] = 'Su plan no permite acceso este día'; continue; }
            if (!empty($rules['from']) && !empty($rules['to']) && ($now->format('H:i') < $rules['from'] || $now->format('H:i') > $rules['to'])) {
                $reasons[] = "Su plan permite acceso de {$rules['from']} a {$rules['to']}"; continue;
            }
            $overdue = (float) $this->t->value("SELECT COALESCE(SUM(balance), 0) FROM receivables WHERE organization_id = :org AND member_id = :m
                AND status IN ('pending','partial') AND due_on < :today", ['m' => $memberId, 'today' => $today]);
            if ($overdue > 0) {
                return ['color' => 'yellow', 'label' => 'Requiere revisión', 'reasons' => ['Saldo vencido de ' . money($overdue)], 'membership' => $mm];
            }
            $pendingThis = (float) $this->t->value("SELECT COALESCE(SUM(r.balance), 0) FROM membership_periods p JOIN receivables r ON r.id = p.receivable_id
                WHERE p.organization_id = :org AND p.member_membership_id = :mm AND r.status IN ('pending','partial')", ['mm' => $mm['id']]);
            if ($pendingThis > 0) {
                return ['color' => 'yellow', 'label' => 'Requiere revisión', 'reasons' => ['Membresía con saldo pendiente de ' . money($pendingThis)], 'membership' => $mm];
            }
            $left = $mm['access_limit'] !== null ? ((int) $mm['access_limit'] - (int) $mm['accesses_used']) . ' visita(s) disponibles' : null;
            return ['color' => 'green', 'label' => 'Acceso autorizado', 'reasons' => array_filter(['Vigente' . ($mm['ends_on'] ? ' hasta ' . local_date($mm['ends_on']) : ''), $left]), 'membership' => $mm];
        }
        return ['color' => 'red', 'label' => 'Acceso rechazado', 'reasons' => $reasons ?: ['Sin membresía vigente'], 'membership' => null];
    }

    // ---------- Tarea diaria ----------

    /** Vence membresías, reactiva congelamientos cumplidos y recalcula estados de socios. Para todas las empresas. */
    public function dailyMaintenance(): array
    {
        $counts = ['expired' => 0, 'unfrozen' => 0];
        foreach ($this->db->all("SELECT o.id, o.timezone FROM organizations o WHERE o.status <> 'cancelled'") as $org) {
            $today = today_local($org['timezone']);
            $touched = [];
            foreach ($this->db->all("SELECT f.member_membership_id AS id, mm.member_id, DATE_ADD(f.starts_on, INTERVAL f.planned_days DAY) AS end_on
                FROM membership_freezes f JOIN member_memberships mm ON mm.id = f.member_membership_id
                WHERE f.organization_id = ? AND f.ended_on IS NULL AND mm.status = 'frozen' AND DATE_ADD(f.starts_on, INTERVAL f.planned_days DAY) <= ?", [$org['id'], $today]) as $r) {
                $this->withTenant((int) $org['id'], fn () => $this->unfreeze((int) $r['id'], (string) $r['end_on']));
                $counts['unfrozen']++;
                $touched[$r['member_id']] = true;
            }
            foreach ($this->db->all("SELECT id, member_id FROM member_memberships WHERE organization_id = ? AND status = 'active' AND ends_on < ?", [$org['id'], $today]) as $r) {
                $this->db->update('member_memberships', ['status' => 'expired', 'updated_at' => Database::now()], ['id' => $r['id']]);
                app()->audit()->log('membership.expired', 'member_membership', $r['id'], ['status' => 'active'], ['status' => 'expired'], organizationId: (int) $org['id'], origin: 'cron');
                $counts['expired']++;
                $touched[$r['member_id']] = true;
            }
            foreach (array_keys($touched) as $mid) {
                $this->withTenant((int) $org['id'], fn () => $this->members->recomputeStatus((int) $mid));
            }
        }
        return $counts;
    }

    private function withTenant(int $orgId, callable $fn): mixed
    {
        $ctx = tenant();
        $had = $ctx->has() ? [$ctx->organization(), $ctx->allowedBranchIds(), $ctx->hasAllBranches(), $ctx->branchId()] : null;
        $org = $this->db->one('SELECT * FROM organizations WHERE id = ?', [$orgId]);
        $ctx->set($org, [], true, null);
        try {
            return $fn();
        } finally {
            $had ? $ctx->set(...$had) : $ctx->clear();
        }
    }
}
