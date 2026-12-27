<?php
declare(strict_types=1);

namespace App\Domain\Audit;

use App\Core\Database;

/**
 * Bitácora de solo inserción con hash encadenado.
 * hash = SHA256(prev_hash . "|" . contenido canónico). Alterar cualquier fila rompe la cadena.
 */
final class AuditLogger
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(private Database $db)
    {
    }

    public function log(
        string $action,
        ?string $entityType = null,
        int|string|null $entityId = null,
        ?array $old = null,
        ?array $new = null,
        ?int $organizationId = null,
        ?int $branchId = null,
        ?int $userId = null,
        string $origin = 'web',
    ): void {
        $req = app()->request;
        if ($organizationId === null && tenant()->has()) {
            $organizationId = tenant()->id();
        }
        if ($userId === null) {
            $userId = auth()->id();
        }
        if ($branchId === null && tenant()->has()) {
            $branchId = tenant()->branchId();
        }
        [$old, $new] = self::diff($old, $new);
        $row = [
            'organization_id' => $organizationId,
            'branch_id' => $branchId,
            'user_id' => $userId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId === null ? null : (string) $entityId,
            'old_values' => $old === null ? null : self::canonicalJson($old),
            'new_values' => $new === null ? null : self::canonicalJson($new),
            'origin' => PHP_SAPI === 'cli' && !app()->config('testing') ? 'console' : $origin,
            'ip' => $req?->ip(),
            'user_agent' => $req?->userAgent(),
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
        ];
        $this->db->transaction(function (Database $db) use ($row) {
            // Lectura con bloqueo: serializa la cadena entre peticiones concurrentes.
            $prev = $db->value('SELECT hash FROM audit_logs ORDER BY id DESC LIMIT 1 FOR UPDATE') ?? self::GENESIS;
            $row['prev_hash'] = $prev;
            $row['hash'] = self::hash($prev, $row);
            $db->insert('audit_logs', $row);
        });
    }

    /** Recorre la bitácora completa. @return array{ok: bool, checked: int, broken_at: ?int} */
    public function verify(): array
    {
        $prev = self::GENESIS;
        $checked = 0;
        $lastId = 0;
        do {
            $rows = $this->db->all('SELECT * FROM audit_logs WHERE id > ? ORDER BY id LIMIT 1000', [$lastId]);
            foreach ($rows as $r) {
                $r['old_values'] = $r['old_values'] === null ? null : self::canonicalJson(json_decode($r['old_values'], true));
                $r['new_values'] = $r['new_values'] === null ? null : self::canonicalJson(json_decode($r['new_values'], true));
                if ($r['prev_hash'] !== $prev || !hash_equals($r['hash'], self::hash($prev, $r))) {
                    return ['ok' => false, 'checked' => $checked, 'broken_at' => (int) $r['id']];
                }
                $prev = $r['hash'];
                $lastId = (int) $r['id'];
                $checked++;
            }
        } while (count($rows) === 1000);
        return ['ok' => true, 'checked' => $checked, 'broken_at' => null];
    }

    private static function hash(string $prev, array $r): string
    {
        $fields = ['organization_id', 'branch_id', 'user_id', 'action', 'entity_type', 'entity_id',
            'old_values', 'new_values', 'origin', 'ip', 'user_agent', 'created_at'];
        $parts = [];
        foreach ($fields as $f) {
            $parts[] = $r[$f] === null ? "\0" : (string) $r[$f];
        }
        return hash('sha256', $prev . '|' . implode('|', $parts));
    }

    public static function canonicalJson(array $data): string
    {
        $sort = function (array $a) use (&$sort): array {
            if (!array_is_list($a)) {
                ksort($a, SORT_STRING);
            }
            foreach ($a as $k => $v) {
                $a[$k] = is_array($v) ? $sort($v) : (is_float($v) || is_int($v) || is_bool($v) ? (string) (is_bool($v) ? (int) $v : $v) : $v);
            }
            return $a;
        };
        return json_encode($sort($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Deja solo los campos que cambiaron y nunca guarda secretos. */
    private static function diff(?array $old, ?array $new): array
    {
        $secret = ['password', 'mfa_secret', 'mfa_recovery_codes', 'token_hash', 'remember_token'];
        foreach ($secret as $s) {
            unset($old[$s], $new[$s]);
        }
        $old = $old === [] ? null : $old;
        $new = $new === [] ? null : $new;
        if ($old !== null && $new !== null) {
            foreach ($new as $k => $v) {
                if (array_key_exists($k, $old) && (string) json_encode($old[$k]) === (string) json_encode($v)) {
                    unset($old[$k], $new[$k]);
                }
            }
            foreach (['updated_at', 'created_at'] as $ts) {
                unset($old[$ts], $new[$ts]);
            }
        }
        return [$old ?: null, $new ?: null];
    }
}
