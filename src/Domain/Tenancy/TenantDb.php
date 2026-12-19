<?php
declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Core\Database;

/**
 * Acceso a tablas de empresa. Obliga a filtrar por la empresa del contexto:
 * - all/one/value: el SQL debe contener ":org" y el parámetro se inyecta desde el contexto
 *   (si el llamador manda su propio "org", se rechaza).
 * - insert: asigna organization_id desde el contexto.
 * - update/find: agregan organization_id al WHERE.
 * Sin contexto de empresa, cualquier llamada lanza excepción (nunca regresa datos de todas).
 */
final class TenantDb
{
    public function __construct(private Database $db, private TenantContext $ctx)
    {
    }

    private function params(string $sql, array $params): array
    {
        if (!str_contains($sql, ':org')) {
            throw new \LogicException('Consulta de empresa sin filtro :org');
        }
        if (array_key_exists('org', $params)) {
            throw new \LogicException('El parámetro :org lo asigna el contexto, no el llamador');
        }
        return $params + ['org' => $this->ctx->id()];
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->db->all($sql, $this->params($sql, $params));
    }

    public function one(string $sql, array $params = []): ?array
    {
        return $this->db->one($sql, $this->params($sql, $params));
    }

    public function value(string $sql, array $params = []): mixed
    {
        return $this->db->value($sql, $this->params($sql, $params));
    }

    /** UPDATE/INSERT … SELECT con filtro :org obligatorio. */
    public function query(string $sql, array $params = []): \PDOStatement
    {
        return $this->db->query($sql, $this->params($sql, $params));
    }

    public function find(string $table, int $id): ?array
    {
        return $this->db->one('SELECT * FROM ' . Database::ident($table) . ' WHERE id = :id AND organization_id = :org',
            ['id' => $id, 'org' => $this->ctx->id()]);
    }

    public function findOrFail(string $table, int $id): array
    {
        return $this->find($table, $id) ?? throw new \App\Core\HttpException(404);
    }

    public function insert(string $table, array $data): int
    {
        unset($data['organization_id']);
        return $this->db->insert($table, ['organization_id' => $this->ctx->id()] + $data);
    }

    public function update(string $table, array $data, array $where): int
    {
        unset($data['organization_id']);
        return $this->db->update($table, $data, $where + ['organization_id' => $this->ctx->id()]);
    }

    public function delete(string $table, array $where): int
    {
        $cond = [];
        $params = ['org' => $this->ctx->id()];
        foreach ($where as $c => $v) {
            $cond[] = Database::ident($c) . ' = :w_' . $c;
            $params['w_' . $c] = $v;
        }
        $cond[] = 'organization_id = :org';
        return $this->db->query('DELETE FROM ' . Database::ident($table) . ' WHERE ' . implode(' AND ', $cond), $params)->rowCount();
    }
}
