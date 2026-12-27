<?php
declare(strict_types=1);

namespace App\Console;

use App\Core\Database;
use App\Domain\Identity\Gate;

/** Catálogos base. Idempotente: se puede ejecutar en cada despliegue. */
final class Seeder
{
    public function __construct(private Database $db, private string $base)
    {
    }

    public function run(): array
    {
        $out = array_merge($this->permissions(), $this->plans());
        foreach ($this->db->all('SELECT id FROM organizations') as $o) {
            (new \App\Domain\Tenancy\OrganizationDefaults($this->db))->ensure((int) $o['id']);
        }
        return $out;
    }

    /** Sincroniza el catálogo de permisos y agrega los nuevos permisos a los roles cuyas plantillas los incluyen. */
    public function permissions(): array
    {
        $cfg = require $this->base . '/config/permissions.php';
        $new = [];
        foreach ($cfg['modules'] as $module => [$name, $actions]) {
            foreach ($actions as $a) {
                $key = "$module.$a";
                $desc = $cfg['actions'][$a] . ' · ' . $name;
                $exists = $this->db->value('SELECT id FROM permissions WHERE `key` = ?', [$key]);
                if ($exists) {
                    $this->db->update('permissions', ['description' => $desc], ['id' => $exists]);
                } else {
                    $this->db->insert('permissions', ['key' => $key, 'module' => $module, 'action' => $a, 'description' => $desc]);
                    $new[] = $key;
                }
            }
        }
        // Permisos nuevos en roles del sistema existentes (no toca roles personalizados).
        if ($new) {
            $ids = array_column($this->db->all('SELECT id, `key` FROM permissions'), 'id', 'key');
            foreach ($cfg['role_templates'] as $roleKey => [, , $patterns]) {
                foreach (Gate::expand($patterns, $new) as $pk) {
                    $this->db->query('INSERT IGNORE INTO permission_role (role_id, permission_id) SELECT id, ? FROM roles WHERE `key` = ? AND is_system = 1', [$ids[$pk], $roleKey]);
                }
            }
        }
        return ['Permisos: ' . count($new) . ' nuevos, ' . (int) $this->db->value('SELECT COUNT(*) FROM permissions') . ' en total'];
    }

    /**
     * Planes iniciales del prompt maestro. Los precios se crean en 0 a propósito:
     * el superadministrador los define desde el panel SaaS (no se inventan precios).
     */
    public function plans(): array
    {
        $plans = [
            'basico' => ['Básico', 'Para gimnasios que inician: socios, membresías, cobranza y acceso QR.', 10, [
                'max_members' => 100, 'max_branches' => 1, 'max_users' => 3, 'module.qr_access' => 1]],
            'profesional' => ['Profesional', 'Clases, reservaciones, reportes avanzados y punto de venta.', 20, [
                'max_members' => 300, 'max_branches' => 3, 'max_users' => 10, 'module.qr_access' => 1, 'module.classes' => 1,
                'module.reports_advanced' => 1, 'module.pos' => 1]],
            'empresarial' => ['Empresarial', 'Administración centralizada, automatizaciones, inventario y fidelización.', 30, [
                'max_members' => 1000, 'max_branches' => 10, 'max_users' => 40, 'module.qr_access' => 1, 'module.classes' => 1,
                'module.reports_advanced' => 1, 'module.pos' => 1, 'module.inventory' => 1, 'module.automations' => 1, 'module.loyalty' => 1,
                'module.whatsapp' => 1]],
            'corporativo' => ['Corporativo', 'Límites personalizados, módulos especiales y atención prioritaria.', 40, [
                'max_members' => -1, 'max_branches' => -1, 'max_users' => -1, 'module.qr_access' => 1, 'module.classes' => 1,
                'module.reports_advanced' => 1, 'module.pos' => 1, 'module.inventory' => 1, 'module.automations' => 1, 'module.loyalty' => 1,
                'module.whatsapp' => 1, 'module.competitions' => 1, 'support.priority' => 1]],
        ];
        $created = 0;
        foreach ($plans as $key => [$name, $desc, $sort, $features]) {
            if ($this->db->value('SELECT id FROM saas_plans WHERE `key` = ?', [$key])) {
                continue; // nunca sobrescribe cambios hechos desde el panel
            }
            $id = $this->db->insert('saas_plans', ['key' => $key, 'name' => $name, 'description' => $desc, 'price_monthly' => 0,
                'price_yearly' => 0, 'trial_days' => 14, 'is_active' => 1, 'is_public' => 1, 'sort_order' => $sort,
                'created_at' => Database::now(), 'updated_at' => Database::now()]);
            foreach ($features as $f => $v) {
                $this->db->insert('saas_plan_features', ['saas_plan_id' => $id, 'feature_key' => $f, 'value' => (string) $v]);
            }
            $created++;
        }
        return ["Planes SaaS: $created creados (precios en 0: defínelos en el panel SaaS)"];
    }
}
