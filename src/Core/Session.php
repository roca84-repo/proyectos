<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Sesión guardada en base de datos (tabla sessions) para poder listar y revocar dispositivos.
 * En pruebas se usa en memoria (sin cookies).
 */
final class Session
{
    private array $data = [];
    private ?string $id = null;
    private bool $started = false;
    private bool $regenerated = false;
    private ?string $oldId = null;

    public function __construct(
        private Database $db,
        private string $cookie,
        private int $lifetimeMinutes,
        private bool $useCookies = true,
    ) {
    }

    public function start(Request $req): void
    {
        $this->started = true;
        $id = $this->useCookies ? ($_COOKIE[$this->cookie] ?? null) : ($req->attributes['session_id'] ?? null);
        if (is_string($id) && preg_match('/^[a-f0-9]{64}$/', $id)) {
            $row = $this->db->one('SELECT payload, last_activity FROM sessions WHERE id = ?', [$id]);
            if ($row && $row['last_activity'] >= time() - $this->lifetimeMinutes * 60) {
                $this->id = $id;
                $this->data = json_decode($row['payload'], true) ?: [];
            } elseif ($row) {
                $this->db->query('DELETE FROM sessions WHERE id = ?', [$id]);
            }
        }
        if ($this->id === null) {
            $this->id = bin2hex(random_bytes(32));
            $this->data = [];
        }
        // Flash: lo de la petición anterior queda disponible solo en esta.
        $this->data['_flash_old'] = $this->data['_flash_new'] ?? [];
        $this->data['_flash_new'] = [];
    }

    public function id(): string
    {
        return (string) $this->id;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function put(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function forget(string $key): void
    {
        unset($this->data[$key]);
    }

    public function flash(string $key, mixed $value): void
    {
        $this->data['_flash_new'][$key] = $value;
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        return $this->data['_flash_old'][$key] ?? $default;
    }

    /** Nuevo identificador (evita fijación de sesión). */
    public function regenerate(): void
    {
        $this->oldId = $this->id;
        $this->id = bin2hex(random_bytes(32));
        $this->regenerated = true;
    }

    public function invalidate(): void
    {
        $flash = $this->data['_flash_new'] ?? [];
        $this->data = ['_flash_new' => $flash];
        $this->regenerate();
    }

    public function save(Request $req, ?int $userId): void
    {
        if (!$this->started) {
            return;
        }
        if ($this->regenerated && $this->oldId) {
            $this->db->query('DELETE FROM sessions WHERE id = ?', [$this->oldId]);
        }
        $payload = $this->data;
        unset($payload['_flash_old']);
        $now = time();
        $this->db->query(
            'INSERT INTO sessions (id, user_id, ip, user_agent, payload, created_at, last_activity)
             VALUES (:id, :uid, :ip, :ua, :p, :now, :now2)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), ip = VALUES(ip), user_agent = VALUES(user_agent),
               payload = VALUES(payload), last_activity = VALUES(last_activity)',
            ['id' => $this->id, 'uid' => $userId, 'ip' => $req->ip(), 'ua' => $req->userAgent(),
             'p' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'now' => $now, 'now2' => $now]
        );
        if ($this->useCookies && !headers_sent()) {
            setcookie($this->cookie, $this->id, [
                'expires' => 0,
                'path' => '/',
                'secure' => $req->isSecure(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    /** Si la fila fue borrada (revocada) durante la petición, no se vuelve a crear. */
    public function existsInStore(): bool
    {
        return (bool) $this->db->value('SELECT 1 FROM sessions WHERE id = ?', [$this->id]);
    }
}
