<?php
declare(strict_types=1);

namespace App\Domain\Saas;

use App\Core\Database;

/**
 * Suscripciones SaaS (independientes de las membresías de socios).
 * Cada periodo es un registro; renovar o cambiar de plan crea uno nuevo y marca el anterior como "replaced".
 * Los periodos anteriores nunca se editan.
 */
final class SubscriptionService
{
    public function __construct(private Database $db)
    {
    }

    public function create(int $orgId, int $planId, string $cycle, ?string $startsOn = null, bool $trial = false, ?int $previousId = null, ?string $notes = null, string $event = 'created'): int
    {
        return $this->db->transaction(function () use ($orgId, $planId, $cycle, $startsOn, $trial, $previousId, $notes, $event) {
            $plan = $this->db->one('SELECT * FROM saas_plans WHERE id = ?', [$planId]) ?? throw new \DomainException('Plan inexistente');
            if (!$plan['is_active']) {
                throw new \DomainException('El plan no está disponible para contratación.');
            }
            $start = new \DateTimeImmutable($startsOn ?? today_local());
            $trialEnds = null;
            if ($trial && $plan['trial_days'] > 0) {
                $trialEnds = $start->modify('+' . ($plan['trial_days'] - 1) . ' days');
                $ends = $trialEnds;
                $status = 'trial';
            } else {
                $ends = $start->modify($cycle === 'yearly' ? '+1 year' : '+1 month')->modify('-1 day');
                $status = 'active';
            }
            $price = $cycle === 'yearly' ? $plan['price_yearly'] : $plan['price_monthly'];
            $id = $this->db->insert('saas_subscriptions', [
                'organization_id' => $orgId, 'saas_plan_id' => $planId, 'billing_cycle' => $cycle, 'status' => $status,
                'price' => $price, 'currency' => $plan['currency'], 'starts_on' => $start->format('Y-m-d'),
                'ends_on' => $ends->format('Y-m-d'), 'trial_ends_on' => $trialEnds?->format('Y-m-d'),
                'previous_subscription_id' => $previousId, 'notes' => $notes,
                'created_at' => Database::now(), 'updated_at' => Database::now(),
            ]);
            $this->db->update('organizations', ['current_subscription_id' => $id, 'updated_at' => Database::now()], ['id' => $orgId]);
            $this->event($id, $orgId, $event, null, $status, ['plan' => $plan['key'], 'cycle' => $cycle, 'price' => $price,
                'starts_on' => $start->format('Y-m-d'), 'ends_on' => $ends->format('Y-m-d'), 'previous' => $previousId]);
            app()->audit()->log("saas.subscription.$event", 'saas_subscription', $id, null,
                ['plan' => $plan['key'], 'cycle' => $cycle, 'price' => $price, 'ends_on' => $ends->format('Y-m-d')], organizationId: $orgId, origin: 'saas');
            return $id;
        });
    }

    /** Renovación: nuevo periodo que inicia al día siguiente del vencimiento (o hoy si ya venció). */
    public function renew(int $subscriptionId, ?string $cycle = null): int
    {
        return $this->db->transaction(function () use ($subscriptionId, $cycle) {
            $sub = $this->lockCurrent($subscriptionId);
            if (in_array($sub['status'], ['cancelled', 'replaced'], true)) {
                throw new \DomainException('Esta suscripción ya no se puede renovar.');
            }
            $next = (new \DateTimeImmutable($sub['ends_on']))->modify('+1 day')->format('Y-m-d');
            $start = max($next, today_local());
            $this->transition($sub, 'replaced', 'replaced_by_renewal');
            $id = $this->create((int) $sub['organization_id'], (int) $sub['saas_plan_id'], $cycle ?? $sub['billing_cycle'], $start, false, (int) $sub['id'], null, 'renewed');
            $this->reactivateOrganization((int) $sub['organization_id']);
            return $id;
        });
    }

    /** Cambio de plan inmediato: el periodo anterior se conserva como histórico. */
    public function changePlan(int $subscriptionId, int $newPlanId, string $cycle, ?string $notes = null): int
    {
        return $this->db->transaction(function () use ($subscriptionId, $newPlanId, $cycle, $notes) {
            $sub = $this->lockCurrent($subscriptionId);
            if (in_array($sub['status'], ['cancelled', 'replaced'], true)) {
                throw new \DomainException('Esta suscripción ya no está vigente.');
            }
            $this->transition($sub, 'replaced', 'replaced_by_plan_change');
            $id = $this->create((int) $sub['organization_id'], $newPlanId, $cycle, today_local(), false, (int) $sub['id'], $notes, 'plan_changed');
            $this->reactivateOrganization((int) $sub['organization_id']);
            return $id;
        });
    }

    public function suspend(int $subscriptionId, string $reason): void
    {
        $this->db->transaction(function () use ($subscriptionId, $reason) {
            $sub = $this->lockCurrent($subscriptionId);
            if (in_array($sub['status'], ['cancelled', 'replaced', 'suspended'], true)) {
                throw new \DomainException('La suscripción no se puede suspender en su estado actual.');
            }
            $this->transition($sub, 'suspended', 'suspended', ['reason' => $reason]);
            $this->db->update('organizations', ['status' => 'suspended', 'updated_at' => Database::now()], ['id' => $sub['organization_id']]);
        });
    }

    public function reactivate(int $subscriptionId, string $reason): void
    {
        $this->db->transaction(function () use ($subscriptionId, $reason) {
            $sub = $this->lockCurrent($subscriptionId);
            if ($sub['status'] !== 'suspended') {
                throw new \DomainException('Solo se reactivan suscripciones suspendidas.');
            }
            $to = $sub['ends_on'] >= today_local() ? ($sub['trial_ends_on'] ? 'trial' : 'active') : 'past_due';
            $this->transition($sub, $to, 'reactivated', ['reason' => $reason]);
            $this->reactivateOrganization((int) $sub['organization_id']);
        });
    }

    public function cancel(int $subscriptionId, string $reason): void
    {
        $this->db->transaction(function () use ($subscriptionId, $reason) {
            $sub = $this->lockCurrent($subscriptionId);
            if (in_array($sub['status'], ['cancelled', 'replaced'], true)) {
                throw new \DomainException('La suscripción ya no está vigente.');
            }
            $this->transition($sub, 'cancelled', 'cancelled', ['reason' => $reason]);
            $this->db->update('saas_subscriptions', ['cancelled_at' => Database::now()], ['id' => $sub['id']]);
            $this->db->update('organizations', ['status' => 'cancelled', 'updated_at' => Database::now()], ['id' => $sub['organization_id']]);
        });
    }

    /** Tarea diaria: vencidas → past_due (tolerancia) → expired + empresa suspendida. */
    public function processExpirations(?string $today = null): array
    {
        $today ??= today_local('America/Mexico_City');
        $grace = (int) app()->config('saas.grace_days', 7);
        $graceLimit = (new \DateTimeImmutable($today))->modify("-$grace days")->format('Y-m-d');
        $counts = ['past_due' => 0, 'expired' => 0];
        foreach ($this->db->all("SELECT id FROM saas_subscriptions WHERE status IN ('active','trial') AND ends_on < ?", [$today]) as $r) {
            $this->db->transaction(function () use ($r, &$counts) {
                $sub = $this->lockCurrent((int) $r['id']);
                $this->transition($sub, 'past_due', 'past_due', [], 'cron');
                $counts['past_due']++;
            });
        }
        foreach ($this->db->all("SELECT id FROM saas_subscriptions WHERE status = 'past_due' AND ends_on < ?", [$graceLimit]) as $r) {
            $this->db->transaction(function () use ($r, &$counts) {
                $sub = $this->lockCurrent((int) $r['id']);
                $this->transition($sub, 'expired', 'expired', [], 'cron');
                $this->db->update('organizations', ['status' => 'suspended', 'updated_at' => Database::now()], ['id' => $sub['organization_id']]);
                $counts['expired']++;
            });
        }
        return $counts;
    }

    public function history(int $orgId): array
    {
        return $this->db->all(
            'SELECT e.*, s.billing_cycle, s.price, s.starts_on, s.ends_on, p.name AS plan_name, u.name AS user_name
             FROM saas_subscription_events e JOIN saas_subscriptions s ON s.id = e.saas_subscription_id
             JOIN saas_plans p ON p.id = s.saas_plan_id LEFT JOIN users u ON u.id = e.user_id
             WHERE e.organization_id = ? ORDER BY e.id DESC', [$orgId]);
    }

    private function lockCurrent(int $id): array
    {
        return $this->db->one('SELECT * FROM saas_subscriptions WHERE id = ? FOR UPDATE', [$id]) ?? throw new \App\Core\HttpException(404);
    }

    private function transition(array $sub, string $to, string $event, array $data = [], string $origin = 'saas'): void
    {
        $this->db->update('saas_subscriptions', ['status' => $to, 'updated_at' => Database::now()], ['id' => $sub['id']]);
        if ($event !== 'replaced_by_renewal' && $event !== 'replaced_by_plan_change') {
            $this->event((int) $sub['id'], (int) $sub['organization_id'], $event, $sub['status'], $to, $data);
        }
        app()->audit()->log("saas.subscription.status", 'saas_subscription', $sub['id'], ['status' => $sub['status']],
            ['status' => $to] + $data, organizationId: (int) $sub['organization_id'], origin: $origin);
    }

    private function event(int $subId, int $orgId, string $type, ?string $from, ?string $to, array $data): void
    {
        $this->db->insert('saas_subscription_events', [
            'saas_subscription_id' => $subId, 'organization_id' => $orgId, 'type' => $type,
            'from_status' => $from, 'to_status' => $to, 'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
            'user_id' => auth()->id(), 'created_at' => Database::now(),
        ]);
    }

    private function reactivateOrganization(int $orgId): void
    {
        $this->db->query("UPDATE organizations SET status = 'active', updated_at = ? WHERE id = ? AND status = 'suspended'", [Database::now(), $orgId]);
    }
}
