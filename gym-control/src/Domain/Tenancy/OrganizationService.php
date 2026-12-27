<?php
declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Core\Database;
use App\Domain\Identity\Auth;
use App\Domain\Identity\Gate;
use App\Domain\Saas\SubscriptionService;

/** Alta y administración de empresas desde el panel SaaS. */
final class OrganizationService
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Crea empresa + roles plantilla + propietario + sucursal matriz + suscripción, en una transacción.
     * @return array{organization_id: int, owner_id: int}
     */
    public function create(array $org, array $owner, int $planId, string $cycle, bool $trial, string $branchName = 'Matriz'): array
    {
        return $this->db->transaction(function () use ($org, $owner, $planId, $cycle, $trial, $branchName) {
            $now = Database::now();
            $orgId = $this->db->insert('organizations', [
                'name' => $org['name'], 'legal_name' => $org['legal_name'] ?? null, 'rfc' => $org['rfc'] ?? null,
                'business_type' => $org['business_type'] ?? 'gym', 'email' => $org['email'] ?? null, 'phone' => $org['phone'] ?? null,
                'street' => $org['street'] ?? null, 'city' => $org['city'] ?? null, 'state' => $org['state'] ?? null,
                'postal_code' => $org['postal_code'] ?? null, 'timezone' => $org['timezone'] ?? 'America/Mexico_City',
                'currency' => $org['currency'] ?? 'MXN', 'status' => 'active', 'settings' => json_encode(new \stdClass()),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $roleIds = $this->seedRoles($orgId);
            $ownerId = $this->db->insert('users', [
                'organization_id' => $orgId, 'name' => $owner['name'], 'email' => mb_strtolower($owner['email']),
                'password' => Auth::hashPassword($owner['password']), 'is_superadmin' => 0, 'status' => 'active',
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->db->insert('role_user', ['organization_id' => $orgId, 'role_id' => $roleIds['owner'], 'user_id' => $ownerId]);
            $branchId = $this->db->insert('branches', [
                'organization_id' => $orgId, 'name' => $branchName, 'status' => 'active', 'manager_user_id' => $ownerId,
                'city' => $org['city'] ?? null, 'state' => $org['state'] ?? null,
                'opening_hours' => json_encode(new \stdClass()), 'settings' => json_encode(new \stdClass()),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->db->insert('branch_user', ['organization_id' => $orgId, 'branch_id' => $branchId, 'user_id' => $ownerId]);
            app()->audit()->log('saas.organization.created', 'organization', $orgId, null,
                ['name' => $org['name'], 'owner' => $owner['email']], organizationId: $orgId, origin: 'saas');
            app()->make(SubscriptionService::class)->create($orgId, $planId, $cycle, null, $trial);
            (new OrganizationDefaults($this->db))->ensure($orgId);
            return ['organization_id' => $orgId, 'owner_id' => $ownerId];
        });
    }

    /** Copia las plantillas de roles a la empresa. @return array<string,int> key => role_id */
    public function seedRoles(int $orgId): array
    {
        $cfg = require app()->basePath . '/config/permissions.php';
        $perms = $this->db->all('SELECT id, `key` FROM permissions');
        $byKey = array_column($perms, 'id', 'key');
        $ids = [];
        foreach ($cfg['role_templates'] as $key => [$name, $desc, $patterns, $locked, $mfa]) {
            $ids[$key] = $this->db->insert('roles', [
                'organization_id' => $orgId, 'key' => $key, 'name' => $name, 'description' => $desc,
                'is_system' => 1, 'is_locked' => $locked ? 1 : 0, 'requires_mfa' => $mfa ? 1 : 0,
                'created_at' => Database::now(), 'updated_at' => Database::now(),
            ]);
            foreach (Gate::expand($patterns, array_keys($byKey)) as $pk) {
                $this->db->insert('permission_role', ['role_id' => $ids[$key], 'permission_id' => $byKey[$pk]]);
            }
        }
        return $ids;
    }

    public function update(int $orgId, array $data, string $origin = 'web'): void
    {
        $old = $this->db->one('SELECT * FROM organizations WHERE id = ?', [$orgId]);
        $this->db->update('organizations', $data + ['updated_at' => Database::now()], ['id' => $orgId]);
        app()->audit()->log('organization.updated', 'organization', $orgId, array_intersect_key($old, $data), $data, organizationId: $orgId, origin: $origin);
    }

    public function setOverride(int $orgId, string $feature, ?string $value, ?string $reason): void
    {
        $old = $this->db->value('SELECT value FROM organization_feature_overrides WHERE organization_id = ? AND feature_key = ?', [$orgId, $feature]);
        if ($value === null || $value === '') {
            $this->db->query('DELETE FROM organization_feature_overrides WHERE organization_id = ? AND feature_key = ?', [$orgId, $feature]);
        } else {
            $this->db->query(
                'INSERT INTO organization_feature_overrides (organization_id, feature_key, value, reason, created_by, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), reason = VALUES(reason),
                 created_by = VALUES(created_by), updated_at = VALUES(updated_at)',
                [$orgId, $feature, $value, $reason, auth()->id(), Database::now(), Database::now()]
            );
        }
        app()->audit()->log('saas.limit_override', 'organization', $orgId, ['feature' => $feature, 'value' => $old],
            ['feature' => $feature, 'value' => $value, 'reason' => $reason], organizationId: $orgId, origin: 'saas');
    }
}
