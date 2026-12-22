<?php
declare(strict_types=1);

namespace App\Console;

use App\Core\Database;

/**
 * Borra los datos de operación de UNA empresa y conserva socios, usuarios y configuración.
 * Pensado para arrancar en limpio después de pruebas. No toca la bitácora de auditoría (se registra el borrado en ella).
 *
 * Se borra: membresías vendidas, cargos, pagos y reversos, caja (turnos, movimientos, cortes), egresos,
 * clases (horarios, sesiones, reservaciones, consumos), productos y categorías, inventario, compras, traspasos,
 * ventas y devoluciones, asistencias, puntos, canjes, cupones, recuperación, mensajes y ligas de pago.
 * Se conserva: empresa, sucursales, usuarios, roles, socios (con sus notas, documentos y accesos al portal),
 * planes de membresía, métodos de pago, cajas, categorías de gastos, proveedores, actividades, instructores,
 * recompensas, integraciones, plantillas de mensajes y suscripción SaaS.
 */
final class OrgPurge
{
    /** En orden de hijos a padres. */
    public const TABLES = [
        'access_events', 'qr_token_uses', 'class_consumptions', 'class_bookings', 'class_sessions', 'class_schedules',
        'loyalty_ledger', 'reward_redemptions', 'coupon_uses', 'recovery_contacts', 'recovery_tasks', 'messages',
        'online_checkouts', 'payment_links', 'cash_movements', 'cash_counts',
        'sale_return_items', 'sale_returns', 'sale_items', 'sales', 'coupons',
        'purchase_items', 'purchases', 'stock_transfer_items', 'stock_transfers', 'inventory_count_items', 'inventory_counts',
        'inventory_movements', 'product_stocks', 'products', 'product_categories',
        'expenses', 'payment_reversals', 'payment_applications', 'payments', 'cash_sessions',
        'receivables', 'membership_freezes', 'membership_periods', 'member_memberships',
    ];

    public function __construct(private Database $db, private \Closure $out)
    {
    }

    /** @return array<string,int> renglones por tabla */
    public function counts(int $orgId): array
    {
        $c = [];
        foreach (self::TABLES as $t) {
            $c[$t] = (int) $this->db->value("SELECT COUNT(*) FROM `$t` WHERE organization_id = ?", [$orgId]);
        }
        return $c;
    }

    /** @return array<string,int> renglones borrados por tabla */
    public function run(int $orgId): array
    {
        $before = $this->counts($orgId);
        $triggers = $this->dropDeleteTriggers();
        $done = [];
        try {
            $this->db->query('SET FOREIGN_KEY_CHECKS = 0');
            foreach (self::TABLES as $t) {
                if ($before[$t] > 0) {
                    $done[$t] = $this->db->query("DELETE FROM `$t` WHERE organization_id = ?", [$orgId])->rowCount();
                }
            }
            // Sin membresías, ningún socio queda vigente.
            $done['members (estado → inactivo)'] = $this->db->query("UPDATE members SET status = 'inactive', booking_blocked_until = NULL, updated_at = ?
                WHERE organization_id = ? AND status IN ('active','expired','suspended')", [Database::now(), $orgId])->rowCount();
        } finally {
            $this->db->query('SET FOREIGN_KEY_CHECKS = 1');
            $this->restoreTriggers($triggers);
        }
        return $done;
    }

    /** @return list<string> sentencias para volver a crear los triggers */
    private function dropDeleteTriggers(): array
    {
        $in = implode(',', array_map(fn ($t) => "'$t'", self::TABLES));
        $rows = $this->db->all("SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema = DATABASE()
            AND event_manipulation = 'DELETE' AND event_object_table IN ($in)");
        $create = [];
        foreach ($rows as $r) {
            $name = $r['trigger_name'] ?? $r['TRIGGER_NAME'];
            $show = $this->db->one("SHOW CREATE TRIGGER `$name`");
            $sql = $show['SQL Original Statement'] ?? '';
            // Sin DEFINER para no requerir privilegios de superusuario al recrearlo.
            $sql = preg_replace('/\bDEFINER\s*=\s*`[^`]*`@`[^`]*`\s*/i', '', $sql);
            $this->db->query("DROP TRIGGER `$name`");
            $create[] = $sql;
        }
        ($this->out)(count($create) . ' protecciones contra borrado suspendidas temporalmente.');
        return $create;
    }

    /** @param list<string> $sqls */
    private function restoreTriggers(array $sqls): void
    {
        $ok = 0;
        foreach ($sqls as $sql) {
            try {
                $this->db->query($sql);
                $ok++;
            } catch (\Throwable $e) {
                ($this->out)('ADVERTENCIA: no se pudo restaurar una protección: ' . $e->getMessage() . "\n  $sql");
            }
        }
        ($this->out)("$ok de " . count($sqls) . ' protecciones restauradas.');
    }
}
