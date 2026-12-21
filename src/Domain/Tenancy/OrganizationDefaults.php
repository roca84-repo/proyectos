<?php
declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Core\Database;

/** Catálogos operativos iniciales de cada empresa. Idempotente: no toca lo que ya existe. */
final class OrganizationDefaults
{
    public function __construct(private Database $db)
    {
    }

    public function ensure(int $orgId): void
    {
        $methods = [['Efectivo', 'cash', 0], ['Transferencia', 'transfer', 1], ['Tarjeta', 'card', 0], ['Terminal bancaria', 'terminal', 1]];
        foreach ($methods as $i => [$name, $kind, $ref]) {
            $this->db->query('INSERT IGNORE INTO payment_methods (organization_id, name, kind, requires_reference, sort_order) VALUES (?, ?, ?, ?, ?)',
                [$orgId, $name, $kind, $ref, $i]);
        }
        foreach (['Renta', 'Servicios (luz, agua, internet)', 'Nómina', 'Mantenimiento', 'Equipo', 'Limpieza', 'Publicidad', 'Compra de mercancía', 'Otros'] as $c) {
            $this->db->query('INSERT IGNORE INTO expense_categories (organization_id, name) VALUES (?, ?)', [$orgId, $c]);
        }
        foreach ($this->db->all('SELECT id FROM branches WHERE organization_id = ? AND deleted_at IS NULL', [$orgId]) as $b) {
            $this->ensureRegister($orgId, (int) $b['id']);
        }
    }

    public function ensureRegister(int $orgId, int $branchId): void
    {
        if (!$this->db->value('SELECT id FROM cash_registers WHERE organization_id = ? AND branch_id = ?', [$orgId, $branchId])) {
            $this->db->insert('cash_registers', ['organization_id' => $orgId, 'branch_id' => $branchId, 'name' => 'Caja principal', 'created_at' => Database::now()]);
        }
    }
}
