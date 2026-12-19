<?php
declare(strict_types=1);

namespace App\Domain\Identity;

use App\Core\Database;

/** Autorización RBAC: permisos efectivos = unión de los permisos de los roles del usuario. */
final class Gate
{
    private array $cache = [];

    public function __construct(private Database $db)
    {
    }

    public function permissionsFor(?array $user): array
    {
        if (!$user || $user['status'] !== 'active') {
            return [];
        }
        $id = (int) $user['id'];
        if (!isset($this->cache[$id])) {
            if ($user['is_superadmin']) {
                $this->cache[$id] = ['saas.*' => true];
            } else {
                $rows = $this->db->all(
                    'SELECT DISTINCT p.`key`, r.is_locked FROM role_user ru
                     JOIN roles r ON r.id = ru.role_id AND r.organization_id = ru.organization_id
                     LEFT JOIN permission_role pr ON pr.role_id = r.id
                     LEFT JOIN permissions p ON p.id = pr.permission_id
                     WHERE ru.user_id = :u AND ru.organization_id = :o',
                    ['u' => $id, 'o' => (int) $user['organization_id']]
                );
                $perms = [];
                foreach ($rows as $r) {
                    if ($r['is_locked']) {
                        $perms['*'] = true;
                    }
                    if ($r['key']) {
                        $perms[$r['key']] = true;
                    }
                }
                $this->cache[$id] = $perms;
            }
        }
        return $this->cache[$id];
    }

    public function allows(?array $user, string $permission): bool
    {
        $perms = $this->permissionsFor($user);
        if (str_starts_with($permission, 'saas.')) {
            return isset($perms['saas.*']);
        }
        return isset($perms['*']) || isset($perms[$permission]);
    }

    public function forget(): void
    {
        $this->cache = [];
    }

    /** Expande patrones de plantilla ('*', 'members.*', '!roles.delete') a llaves del catálogo. */
    public static function expand(array $patterns, array $allKeys): array
    {
        $result = [];
        foreach ($patterns as $p) {
            if (str_starts_with($p, '!')) {
                continue;
            }
            foreach ($allKeys as $k) {
                if ($p === '*' || $p === $k || (str_ends_with($p, '.*') && str_starts_with($k, substr($p, 0, -1)))) {
                    $result[$k] = true;
                }
            }
        }
        foreach ($patterns as $p) {
            if (str_starts_with($p, '!')) {
                unset($result[substr($p, 1)]);
            }
        }
        return array_keys($result);
    }
}
