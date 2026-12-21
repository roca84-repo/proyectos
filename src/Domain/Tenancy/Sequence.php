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
        // Un solo enunciado que crea o incrementa el contador con bloqueo exclusivo inmediato.
        // (INSERT IGNORE + SELECT … FOR UPDATE provocaba bloqueos mutuos entre dos cajas cobrando al mismo tiempo.)
        $this->db->query('INSERT INTO sequences (organization_id, name, value) VALUES (?, ?, LAST_INSERT_ID(1))
            ON DUPLICATE KEY UPDATE value = LAST_INSERT_ID(value + 1)', [$orgId, $name]);
        return (int) $this->db->value('SELECT LAST_INSERT_ID()');
    }

    public function folio(int $orgId, string $name, string $prefix): string
    {
        return sprintf('%s-%06d', $prefix, $this->next($orgId, $name));
    }
}
