<?php
declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\Identity\Auth;
use App\Domain\Identity\Gate;
use App\Domain\Saas\PlanLimits;

/**
 * Sucursales, usuarios del personal y roles de la empresa activa.
 * Todo pasa por TenantDb: es imposible leer o tocar otra empresa.
 */
final class StaffService
{
    public function __construct(private Database $db, private TenantDb $t, private PlanLimits $limits, private Gate $gate)
    {
    }

    // ---------- Sucursales ----------

    public function branches(bool $includeDeleted = false): array
    {
        return $this->t->all(
            'SELECT b.*, u.name AS manager_name,
               (SELECT COUNT(*) FROM branch_user bu WHERE bu.branch_id = b.id) AS users_count
             FROM branches b LEFT JOIN users u ON u.id = b.manager_user_id
             WHERE b.organization_id = :org' . ($includeDeleted ? '' : ' AND b.deleted_at IS NULL') . ' ORDER BY b.name'
        );
    }

    public function createBranch(array $data): int
    {
        $this->assertManager($data['manager_user_id'] ?? null);
        return $this->limits->guard(tenant()->id(), 'max_branches', function () use ($data) {
            $id = $this->t->insert('branches', $this->branchRow($data) + ['created_at' => Database::now()]);
            (new OrganizationDefaults($this->db))->ensureRegister(tenant()->id(), $id);
            // El usuario que la crea y los usuarios con acceso total la ven de inmediato.
            app()->audit()->log('branch.created', 'branch', $id, null, $data);
            return $id;
        });
    }

    public function updateBranch(int $id, array $data): void
    {
        $old = $this->t->findOrFail('branches', $id);
        $this->assertManager($data['manager_user_id'] ?? null);
        $row = $this->branchRow($data);
        $this->t->update('branches', $row, ['id' => $id]);
        app()->audit()->log('branch.updated', 'branch', $id, $old, $row);
    }

    public function deactivateBranch(int $id): void
    {
        $b = $this->t->findOrFail('branches', $id);
        $active = (int) $this->t->value("SELECT COUNT(*) FROM branches WHERE organization_id = :org AND status = 'active' AND deleted_at IS NULL");
        if ($b['status'] === 'active' && $active <= 1) {
            throw new \DomainException('Debe existir al menos una sucursal activa.');
        }
        $this->t->update('branches', ['status' => 'inactive', 'updated_at' => Database::now()], ['id' => $id]);
        app()->audit()->log('branch.deactivated', 'branch', $id, ['status' => $b['status']], ['status' => 'inactive']);
    }

    private function branchRow(array $d): array
    {
        return [
            'name' => $d['name'], 'street' => $d['street'] ?? null, 'city' => $d['city'] ?? null, 'state' => $d['state'] ?? null,
            'postal_code' => $d['postal_code'] ?? null, 'phone' => $d['phone'] ?? null,
            'manager_user_id' => $d['manager_user_id'] ?? null, 'status' => $d['status'] ?? 'active',
            'opening_hours' => json_encode($d['opening_hours'] ?? new \stdClass(), JSON_UNESCAPED_UNICODE),
            'updated_at' => Database::now(),
        ];
    }

    private function assertManager(?int $userId): void
    {
        if ($userId && !$this->t->find('users', $userId)) {
            throw new HttpException(422, 'El responsable no pertenece a tu empresa.');
        }
    }

    // ---------- Usuarios ----------

    public function users(array $filters = []): array
    {
        $sql = "SELECT u.id, u.name, u.email, u.phone, u.status, u.mfa_enabled_at, u.last_login_at, u.locked_until,
                  GROUP_CONCAT(DISTINCT r.name ORDER BY r.name SEPARATOR ', ') AS roles,
                  GROUP_CONCAT(DISTINCT b.name ORDER BY b.name SEPARATOR ', ') AS branches
                FROM users u
                LEFT JOIN role_user ru ON ru.user_id = u.id LEFT JOIN roles r ON r.id = ru.role_id
                LEFT JOIN branch_user bu ON bu.user_id = u.id LEFT JOIN branches b ON b.id = bu.branch_id
                WHERE u.organization_id = :org";
        $p = [];
        if (!empty($filters['q'])) {
            $sql .= ' AND (u.name LIKE :q OR u.email LIKE :q2)';
            $p['q'] = $p['q2'] = '%' . $filters['q'] . '%';
        }
        if (!empty($filters['status'])) {
            $sql .= ' AND u.status = :st';
            $p['st'] = $filters['status'];
        }
        if (!empty($filters['branch_id'])) {
            $sql .= ' AND EXISTS (SELECT 1 FROM branch_user x WHERE x.user_id = u.id AND x.branch_id = :bid)';
            $p['bid'] = (int) $filters['branch_id'];
        }
        return $this->t->all($sql . ' GROUP BY u.id ORDER BY u.name', $p);
    }

    public function userRoleIds(int $userId): array
    {
        return array_map('intval', array_column($this->t->all('SELECT role_id FROM role_user WHERE organization_id = :org AND user_id = :u', ['u' => $userId]), 'role_id'));
    }

    public function userBranchIds(int $userId): array
    {
        return array_map('intval', array_column($this->t->all('SELECT branch_id FROM branch_user WHERE organization_id = :org AND user_id = :u', ['u' => $userId]), 'branch_id'));
    }

    public function createUser(array $d, array $actor): int
    {
        $this->assertAssignable($d['role_ids'], $d['branch_ids'], $actor);
        return $this->limits->guard(tenant()->id(), 'max_users', function () use ($d) {
            $id = $this->t->insert('users', [
                'name' => $d['name'], 'email' => $d['email'], 'phone' => $d['phone'] ?? null,
                'password' => Auth::hashPassword($d['password']), 'status' => 'active', 'is_superadmin' => 0,
                'created_at' => Database::now(), 'updated_at' => Database::now(),
            ]);
            $this->syncAssignments($id, $d['role_ids'], $d['branch_ids']);
            app()->audit()->log('user.created', 'user', $id, null,
                ['name' => $d['name'], 'email' => $d['email'], 'roles' => $d['role_ids'], 'branches' => $d['branch_ids']]);
            return $id;
        });
    }

    public function updateUser(int $id, array $d, array $actor): void
    {
        $user = $this->t->findOrFail('users', $id);
        $this->assertAssignable($d['role_ids'], $d['branch_ids'], $actor);
        $oldRoles = $this->userRoleIds($id);
        $oldBranches = $this->userBranchIds($id);
        $this->db->transaction(function () use ($id, $d, $user, $oldRoles) {
            if ($this->isLastOwner($id) && !in_array($this->ownerRoleId(), array_map('intval', $d['role_ids']), true)) {
                throw new \DomainException('No puedes quitar el rol de Propietario al único propietario.');
            }
            $this->t->update('users', ['name' => $d['name'], 'email' => $d['email'], 'phone' => $d['phone'] ?? null, 'updated_at' => Database::now()], ['id' => $id]);
            $this->syncAssignments($id, $d['role_ids'], $d['branch_ids']);
        });
        $this->gate->forget();
        app()->audit()->log('user.updated', 'user', $id,
            ['name' => $user['name'], 'email' => $user['email'], 'roles' => $oldRoles, 'branches' => $oldBranches],
            ['name' => $d['name'], 'email' => $d['email'], 'roles' => array_map('intval', $d['role_ids']), 'branches' => array_map('intval', $d['branch_ids'])]);
    }

    /** El administrador fija una nueva contraseña a otro usuario de su empresa. */
    public function setUserPassword(int $id, string $password, array $actor): void
    {
        $user = $this->t->findOrFail('users', $id);
        if ($id === (int) $actor['id']) {
            throw new \DomainException('Cambia tu propia contraseña desde «Mi cuenta».');
        }
        if (!empty($user['is_superadmin'])) {
            throw new HttpException(403, 'No puedes cambiar la contraseña de este usuario.');
        }
        // Solo quien podría asignar todos sus roles puede cambiarle la contraseña (evita escalar privilegios).
        $this->assertAssignable($this->userRoleIds($id), $this->userBranchIds($id) ?: [tenant()->branchId()], $actor);
        app()->make(\App\Domain\Identity\AccountService::class)->setPassword($user, $password);
    }

    public function setUserStatus(int $id, string $status, array $actor): void
    {
        $user = $this->t->findOrFail('users', $id);
        if ($id === (int) $actor['id']) {
            throw new \DomainException('No puedes desactivar tu propia cuenta.');
        }
        if ($status === 'disabled' && $this->isLastOwner($id)) {
            throw new \DomainException('No puedes desactivar al único propietario.');
        }
        $apply = function () use ($id, $status) {
            $this->t->update('users', ['status' => $status, 'updated_at' => Database::now()], ['id' => $id]);
            if ($status === 'disabled') {
                $this->db->query('DELETE FROM sessions WHERE user_id = ?', [$id]);
            }
        };
        $status === 'active' && $user['status'] !== 'active' ? $this->limits->guard(tenant()->id(), 'max_users', $apply) : $apply();
        app()->audit()->log($status === 'active' ? 'user.enabled' : 'user.disabled', 'user', $id, ['status' => $user['status']], ['status' => $status]);
    }

    private function syncAssignments(int $userId, array $roleIds, array $branchIds): void
    {
        $this->t->delete('role_user', ['user_id' => $userId]);
        $this->t->delete('branch_user', ['user_id' => $userId]);
        foreach (array_unique(array_map('intval', $roleIds)) as $r) {
            $this->t->insert('role_user', ['role_id' => $r, 'user_id' => $userId]); // FK compuesta impide roles de otra empresa
        }
        foreach (array_unique(array_map('intval', $branchIds)) as $b) {
            $this->t->insert('branch_user', ['branch_id' => $b, 'user_id' => $userId]);
        }
    }

    /**
     * Anti-escalamiento: solo se asignan roles de la empresa, sin permisos que el actor no tenga,
     * y sucursales a las que el actor tiene acceso.
     */
    private function assertAssignable(array $roleIds, array $branchIds, array $actor): void
    {
        if ($roleIds === [] || $branchIds === []) {
            throw new \DomainException('Asigna al menos un rol y una sucursal.');
        }
        $actorPerms = $this->gate->permissionsFor($actor);
        foreach ($roleIds as $rid) {
            $role = $this->t->find('roles', (int) $rid) ?? throw new HttpException(422, 'Rol inválido.');
            if (isset($actorPerms['*'])) {
                continue;
            }
            if ($role['is_locked']) {
                throw new HttpException(403, 'Solo un propietario puede asignar el rol de Propietario.');
            }
            foreach ($this->rolePermissionKeys((int) $rid) as $k) {
                if (!isset($actorPerms[$k])) {
                    throw new HttpException(403, 'No puedes asignar un rol con permisos que tú no tienes.');
                }
            }
        }
        foreach ($branchIds as $bid) {
            if (!$this->t->find('branches', (int) $bid)) {
                throw new HttpException(422, 'Sucursal inválida.');
            }
            tenant()->assertBranch((int) $bid);
        }
    }

    private function ownerRoleId(): int
    {
        return (int) $this->t->value("SELECT id FROM roles WHERE organization_id = :org AND is_locked = 1 LIMIT 1");
    }

    private function isLastOwner(int $userId): bool
    {
        $owners = $this->t->all(
            "SELECT ru.user_id FROM role_user ru JOIN roles r ON r.id = ru.role_id JOIN users u ON u.id = ru.user_id
             WHERE ru.organization_id = :org AND r.is_locked = 1 AND u.status = 'active'"
        );
        $ids = array_map('intval', array_column($owners, 'user_id'));
        return $ids === [$userId];
    }

    // ---------- Roles ----------

    public function roles(): array
    {
        return $this->t->all(
            'SELECT r.*, (SELECT COUNT(*) FROM role_user ru WHERE ru.role_id = r.id) AS users_count,
               (SELECT COUNT(*) FROM permission_role pr WHERE pr.role_id = r.id) AS perms_count
             FROM roles r WHERE r.organization_id = :org ORDER BY r.is_locked DESC, r.is_system DESC, r.name'
        );
    }

    public function rolePermissionKeys(int $roleId): array
    {
        return array_column($this->t->all(
            'SELECT p.`key` FROM permission_role pr JOIN permissions p ON p.id = pr.permission_id
             JOIN roles r ON r.id = pr.role_id WHERE r.organization_id = :org AND r.id = :r', ['r' => $roleId]), 'key');
    }

    public function saveRole(?int $id, array $d, array $actor): int
    {
        $actorPerms = $this->gate->permissionsFor($actor);
        $valid = array_column($this->db->all('SELECT id, `key` FROM permissions'), 'id', 'key');
        $keys = array_values(array_intersect(array_keys($valid), $d['permissions'] ?? []));
        if (!isset($actorPerms['*'])) {
            foreach ($keys as $k) {
                if (!isset($actorPerms[$k])) {
                    throw new HttpException(403, 'No puedes otorgar permisos que tú no tienes.');
                }
            }
        }
        return $this->db->transaction(function () use ($id, $d, $keys, $valid) {
            if ($id) {
                $role = $this->t->findOrFail('roles', $id);
                if ($role['is_locked']) {
                    throw new \DomainException('El rol de Propietario no se puede editar.');
                }
                $oldKeys = $this->rolePermissionKeys($id);
                $this->t->update('roles', ['name' => $d['name'], 'description' => $d['description'] ?? null,
                    'requires_mfa' => (int) !empty($d['requires_mfa']), 'updated_at' => Database::now()], ['id' => $id]);
                $this->db->query('DELETE FROM permission_role WHERE role_id = ?', [$id]);
            } else {
                $oldKeys = null;
                $id = $this->t->insert('roles', ['key' => 'custom_' . bin2hex(random_bytes(4)), 'name' => $d['name'],
                    'description' => $d['description'] ?? null, 'is_system' => 0, 'is_locked' => 0,
                    'requires_mfa' => (int) !empty($d['requires_mfa']), 'created_at' => Database::now(), 'updated_at' => Database::now()]);
            }
            foreach ($keys as $k) {
                $this->db->insert('permission_role', ['role_id' => $id, 'permission_id' => $valid[$k]]);
            }
            $this->gate->forget();
            app()->audit()->log($oldKeys === null ? 'role.created' : 'role.updated', 'role', $id,
                $oldKeys === null ? null : ['permissions' => $oldKeys], ['name' => $d['name'], 'permissions' => $keys]);
            return $id;
        });
    }

    public function deleteRole(int $id): void
    {
        $role = $this->t->findOrFail('roles', $id);
        if ($role['is_system']) {
            throw new \DomainException('Los roles del sistema no se eliminan; puedes editarlos.');
        }
        if ((int) $this->t->value('SELECT COUNT(*) FROM role_user WHERE organization_id = :org AND role_id = :r', ['r' => $id]) > 0) {
            throw new \DomainException('El rol tiene usuarios asignados.');
        }
        $this->t->delete('roles', ['id' => $id]);
        app()->audit()->log('role.deleted', 'role', $id, ['name' => $role['name']], null);
    }
}
