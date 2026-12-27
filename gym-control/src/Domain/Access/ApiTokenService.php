<?php
declare(strict_types=1);

namespace App\Domain\Access;

use App\Core\Database;
use App\Domain\Tenancy\TenantDb;

/**
 * Llaves de la API para dispositivos (torniquetes, lectores, tablets de recepción).
 * Cada llave pertenece a una empresa y a UNA sucursal, con permisos acotados.
 * Solo se guarda el hash SHA-256; la llave completa se muestra una sola vez.
 */
final class ApiTokenService
{
    public const ABILITIES = [
        'access.validate' => 'Validar accesos (escanear QR)',
        'members.read' => 'Consultar el estado de acceso de un socio',
        'attendance.read' => 'Consultar asistencias',
    ];

    public function __construct(private Database $db, private TenantDb $t)
    {
    }

    public function all(): array
    {
        return $this->t->all('SELECT a.*, b.name AS branch_name FROM api_tokens a JOIN branches b ON b.id = a.branch_id
            WHERE a.organization_id = :org ORDER BY a.revoked_at IS NOT NULL, a.id DESC');
    }

    /** @return string la llave en claro */
    public function create(string $name, int $branchId, array $abilities): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new \DomainException('Escribe un nombre para identificar el dispositivo (máximo 100 caracteres).');
        }
        if (!in_array($branchId, tenant()->allowedBranchIds(), true)) {
            throw new \DomainException('Sucursal no válida.');
        }
        $abilities = array_values(array_intersect(array_keys(self::ABILITIES), $abilities));
        if (!$abilities) {
            throw new \DomainException('Elige al menos un permiso para la llave.');
        }
        $token = 'gc_' . bin2hex(random_bytes(24));
        $id = $this->t->insert('api_tokens', ['branch_id' => $branchId, 'name' => $name, 'token_hash' => hash('sha256', $token),
            'abilities' => json_encode($abilities), 'created_by' => auth()->id(), 'created_at' => Database::now()]);
        app()->audit()->log('api_token.created', 'api_token', $id, null, ['name' => $name, 'branch_id' => $branchId, 'abilities' => $abilities]);
        return $token;
    }

    public function revoke(int $id): void
    {
        $tok = $this->t->findOrFail('api_tokens', $id);
        if ($tok['revoked_at']) {
            return;
        }
        $this->t->update('api_tokens', ['revoked_at' => Database::now()], ['id' => $id]);
        app()->audit()->log('api_token.revoked', 'api_token', $id, null, ['name' => $tok['name']]);
    }

    /** Busca una llave vigente (sin contexto de empresa: se usa para establecerlo). */
    public function find(string $token): ?array
    {
        if (!preg_match('/^gc_[a-f0-9]{48}$/', $token)) {
            return null;
        }
        return $this->db->one('SELECT * FROM api_tokens WHERE token_hash = ? AND revoked_at IS NULL', [hash('sha256', $token)]);
    }
}
