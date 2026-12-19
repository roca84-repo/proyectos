<?php
declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Core\Database;

/** Folios consecutivos por empresa, sin huecos por concurrencia (bloqueo de fila dentro de la transacción). */
final class Sequence
{
    public function __construct(private Database $db)
    {
    }

    public function next(int $orgId, string $name): int
    {
        return $this->db->transaction(function () use ($orgId, $name) {
            $this->db->query('INSERT IGNORE INTO sequences (organization_id, name, value) VALUES (?, ?, 0)', [$orgId, $name]);
            $v = (int) $this->db->value('SELECT value FROM sequences WHERE organization_id = ? AND name = ? FOR UPDATE', [$orgId, $name]) + 1;
            $this->db->query('UPDATE sequences SET value = ? WHERE organization_id = ? AND name = ?', [$v, $orgId, $name]);
            return $v;
        });
    }

    public function folio(int $orgId, string $name, string $prefix): string
    {
        return sprintf('%s-%06d', $prefix, $this->next($orgId, $name));
    }
}
