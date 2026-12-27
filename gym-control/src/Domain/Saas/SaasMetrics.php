<?php
declare(strict_types=1);

namespace App\Domain\Saas;

use App\Core\Database;

/** Indicadores del panel de superadministrador, calculados en vivo desde la base. */
final class SaasMetrics
{
    public function __construct(private Database $db)
    {
    }

    public function summary(string $today): array
    {
        $soon = (new \DateTimeImmutable($today))->modify('+' . app()->config('saas.expiring_soon_days', 15) . ' days')->format('Y-m-d');
        $orgs = $this->db->one("SELECT COUNT(*) total, SUM(status='active') active, SUM(status='suspended') suspended, SUM(status='cancelled') cancelled FROM organizations");
        $current = "s.id = o.current_subscription_id";
        $mrr = (float) $this->db->value(
            "SELECT COALESCE(SUM(CASE s.billing_cycle WHEN 'yearly' THEN s.price / 12 ELSE s.price END), 0)
             FROM organizations o JOIN saas_subscriptions s ON $current WHERE s.status IN ('active','past_due')");
        return [
            'total' => (int) $orgs['total'], 'active' => (int) $orgs['active'], 'suspended' => (int) $orgs['suspended'],
            'cancelled' => (int) $orgs['cancelled'],
            'trial' => (int) $this->db->value("SELECT COUNT(*) FROM organizations o JOIN saas_subscriptions s ON $current WHERE s.status = 'trial'"),
            'overdue' => (int) $this->db->value("SELECT COUNT(*) FROM organizations o JOIN saas_subscriptions s ON $current WHERE s.status IN ('past_due','expired')"),
            'expiring' => $this->db->all(
                "SELECT o.id, o.name, s.ends_on, s.status, p.name plan FROM organizations o JOIN saas_subscriptions s ON $current
                 JOIN saas_plans p ON p.id = s.saas_plan_id WHERE s.status IN ('active','trial') AND s.ends_on BETWEEN ? AND ? ORDER BY s.ends_on",
                [$today, $soon]),
            'mrr' => round($mrr, 2),
            'arr' => round($mrr * 12, 2),
            'by_plan' => $this->db->all(
                "SELECT p.name, COUNT(o.id) total FROM saas_plans p LEFT JOIN saas_subscriptions s ON s.saas_plan_id = p.id
                 LEFT JOIN organizations o ON o.current_subscription_id = s.id AND o.status <> 'cancelled'
                 GROUP BY p.id, p.name, p.sort_order ORDER BY p.sort_order"),
            'movements' => $this->movements($today),
            'usage' => [
                'users' => (int) $this->db->value("SELECT COUNT(*) FROM users WHERE is_superadmin = 0 AND status = 'active'"),
                'branches' => (int) $this->db->value('SELECT COUNT(*) FROM branches WHERE deleted_at IS NULL'),
                'logins_30d' => (int) $this->db->value('SELECT COUNT(*) FROM login_attempts WHERE success = 1 AND created_at >= ?', [gmdate('Y-m-d H:i:s', time() - 30 * 86400)]),
                'active_orgs_30d' => (int) $this->db->value(
                    'SELECT COUNT(DISTINCT u.organization_id) FROM login_attempts l JOIN users u ON u.id = l.user_id
                     WHERE l.success = 1 AND u.organization_id IS NOT NULL AND l.created_at >= ?', [gmdate('Y-m-d H:i:s', time() - 30 * 86400)]),
            ],
            'open_tickets' => (int) $this->db->value("SELECT COUNT(*) FROM support_tickets WHERE status NOT IN ('resuelto','cerrado')"),
        ];
    }

    /** Altas y bajas de los últimos 6 meses. */
    private function movements(string $today): array
    {
        $months = [];
        $start = (new \DateTimeImmutable($today))->modify('first day of this month')->modify('-5 months');
        for ($i = 0; $i < 6; $i++) {
            $m = $start->modify("+$i months");
            $months[$m->format('Y-m')] = ['label' => $m->format('m/Y'), 'new' => 0, 'lost' => 0];
        }
        foreach ($this->db->all("SELECT DATE_FORMAT(created_at, '%Y-%m') m, COUNT(*) n FROM organizations WHERE created_at >= ? GROUP BY m", [$start->format('Y-m-d')]) as $r) {
            if (isset($months[$r['m']])) {
                $months[$r['m']]['new'] = (int) $r['n'];
            }
        }
        foreach ($this->db->all("SELECT DATE_FORMAT(created_at, '%Y-%m') m, COUNT(DISTINCT organization_id) n FROM saas_subscription_events
                                 WHERE type IN ('cancelled','expired') AND created_at >= ? GROUP BY m", [$start->format('Y-m-d')]) as $r) {
            if (isset($months[$r['m']])) {
                $months[$r['m']]['lost'] = (int) $r['n'];
            }
        }
        return array_values($months);
    }
}
