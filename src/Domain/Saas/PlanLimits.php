<?php
declare(strict_types=1);

namespace App\Domain\Saas;

use App\Core\Database;

final class LimitExceeded extends \DomainException
{
}

/**
 * Límites efectivos de una empresa = excepción de la empresa > característica del plan vigente.
 * Nada está codificado: todo sale de saas_plan_features / organization_feature_overrides.
 */
final class PlanLimits
{
    public function __construct(private Database $db)
    {
    }

    public function features(int $organizationId): array
    {
        $planFeatures = $this->db->all(
            'SELECT f.feature_key, f.value FROM organizations o
             JOIN saas_subscriptions s ON s.id = o.current_subscription_id
             JOIN saas_plan_features f ON f.saas_plan_id = s.saas_plan_id
             WHERE o.id = ?',
            [$organizationId]
        );
        $result = [];
        foreach ($planFeatures as $f) {
            $result[$f['feature_key']] = $f['value'];
        }
        foreach ($this->db->all('SELECT feature_key, value FROM organization_feature_overrides WHERE organization_id = ?', [$organizationId]) as $o) {
            $result[$o['feature_key']] = $o['value'];
        }
        return $result;
    }

    /** Límite numérico; -1 ilimitado; 0 si el plan no define la característica. */
    public function limit(int $organizationId, string $feature): int
    {
        return (int) ($this->features($organizationId)[$feature] ?? 0);
    }

    public function enabled(int $organizationId, string $feature): bool
    {
        return ($this->features($organizationId)[$feature] ?? '0') === '1';
    }

    public function usage(int $organizationId): array
    {
        return [
            'max_branches' => (int) $this->db->value('SELECT COUNT(*) FROM branches WHERE organization_id = ? AND deleted_at IS NULL', [$organizationId]),
            'max_users' => (int) $this->db->value("SELECT COUNT(*) FROM users WHERE organization_id = ? AND status = 'active'", [$organizationId]),
            'max_members' => (int) $this->db->value("SELECT COUNT(*) FROM members WHERE organization_id = ? AND status = 'active'", [$organizationId]),
        ];
    }

    /**
     * Ejecuta $create solo si no se rebasa el límite. Bloquea la fila de la empresa
     * para que dos altas simultáneas no superen el límite.
     */
    public function guard(int $organizationId, string $feature, callable $create): mixed
    {
        $blocked = null;
        $result = $this->db->transaction(function () use ($organizationId, $feature, $create, &$blocked) {
            $this->db->value('SELECT id FROM organizations WHERE id = ? FOR UPDATE', [$organizationId]);
            $limit = $this->limit($organizationId, $feature);
            $used = $this->usage($organizationId)[$feature] ?? 0;
            if ($limit !== -1 && $used >= $limit) {
                $blocked = [$limit, $used];
                return null;
            }
            return $create();
        });
        if ($blocked) {
            // Se audita fuera de la transacción para que el registro del intento no se revierta.
            [$limit, $used] = $blocked;
            $label = app()->config("saas.features.$feature.0", $feature);
            app()->audit()->log('saas.limit_reached', 'organization', $organizationId, null,
                ['feature' => $feature, 'limit' => $limit, 'used' => $used], organizationId: $organizationId);
            throw new LimitExceeded("Tu plan permite $limit en «{$label}» y ya tienes $used. Para agregar más, cambia de plan o contacta a soporte.");
        }
        return $result;
    }
}
