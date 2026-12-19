<?php
declare(strict_types=1);

namespace App\Domain\Access;

use App\Core\Crypto;
use App\Core\Database;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\TenantDb;

/**
 * Pantalla de registro de entrada (kiosco) de una sucursal.
 *
 * La pantalla muestra un QR que cambia cada N segundos. El QR es una dirección "/entrada?c=GK1…" firmada
 * con HMAC que prueba que quien la abre está frente a la pantalla en ese momento. En su celular el socio:
 *  - queda identificado si antes abrió su credencial digital en ese teléfono (cookie), o
 *  - escribe su número de teléfono.
 * También puede teclear su teléfono directamente en la pantalla.
 */
final class KioskService
{
    public const PREFIX = 'GK1';
    public const PASS_TTL = 300;   // segundos que tiene el socio para confirmar después de escanear
    public const GRACE = 20;       // segundos de tolerancia tras el cambio de código

    public function __construct(private Database $db, private TenantDb $t, private Crypto $crypto, private AccessService $access)
    {
    }

    private static function key(): string
    {
        return hash_hmac('sha256', 'gymcontrol-kiosk-v1', (string) app()->config('key'), true);
    }

    private static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function unb64(string $s): string|false
    {
        return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }

    // ---------- Administración ----------

    public function all(): array
    {
        return $this->t->all('SELECT k.*, b.name AS branch_name FROM kiosks k JOIN branches b ON b.id = k.branch_id
            WHERE k.organization_id = :org ORDER BY k.revoked_at IS NOT NULL, b.name, k.name');
    }

    public function forBranch(int $branchId): ?array
    {
        return $this->t->one('SELECT * FROM kiosks WHERE organization_id = :org AND branch_id = :b AND revoked_at IS NULL ORDER BY id LIMIT 1', ['b' => $branchId]);
    }

    public function save(?int $id, array $d): int
    {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new \DomainException('Escribe un nombre para la pantalla (máximo 100 caracteres).');
        }
        $secs = (int) ($d['qr_seconds'] ?? 30);
        if ($secs < 15 || $secs > 120) {
            throw new \DomainException('El código debe cambiar cada 15 a 120 segundos.');
        }
        $color = trim((string) ($d['accent_color'] ?? ''));
        if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            throw new \DomainException('Color no válido.');
        }
        $row = ['name' => $name, 'qr_seconds' => $secs, 'allow_phone' => empty($d['allow_phone']) ? 0 : 1,
            'title' => mb_substr(trim((string) ($d['title'] ?? '')), 0, 80) ?: null,
            'subtitle' => mb_substr(trim((string) ($d['subtitle'] ?? '')), 0, 160) ?: null,
            'accent_color' => $color ?: null];
        if ($id) {
            $old = $this->t->findOrFail('kiosks', $id);
            $this->t->update('kiosks', $row, ['id' => $id]);
            app()->audit()->log('kiosk.updated', 'kiosk', $id, array_intersect_key($old, $row), $row);
            return $id;
        }
        $branch = (int) ($d['branch_id'] ?? 0);
        if (!in_array($branch, tenant()->allowedBranchIds(), true)) {
            throw new \DomainException('Sucursal no válida.');
        }
        $token = bin2hex(random_bytes(24));
        $id = $this->t->insert('kiosks', $row + ['branch_id' => $branch, 'token_hash' => hash('sha256', $token),
            'token_enc' => $this->crypto->encrypt($token), 'created_by' => auth()->id(), 'created_at' => Database::now()]);
        app()->audit()->log('kiosk.created', 'kiosk', $id, null, $row + ['branch_id' => $branch]);
        return $id;
    }

    public function setBackground(int $id, ?string $path): void
    {
        $this->t->findOrFail('kiosks', $id);
        $this->t->update('kiosks', ['background_path' => $path], ['id' => $id]);
        app()->audit()->log('kiosk.background_changed', 'kiosk', $id);
    }

    public function revoke(int $id): void
    {
        $k = $this->t->findOrFail('kiosks', $id);
        if (!$k['revoked_at']) {
            $this->t->update('kiosks', ['revoked_at' => Database::now()], ['id' => $id]);
            app()->audit()->log('kiosk.revoked', 'kiosk', $id, null, ['name' => $k['name']]);
        }
    }

    /** Dirección de la pantalla (para abrirla en la tablet o TV). */
    public function url(array $kiosk): string
    {
        return url('/registro?k=' . $this->crypto->decrypt($kiosk['token_enc']));
    }

    // ---------- Pantalla pública ----------

    /** Busca la pantalla por su token y establece la empresa y sucursal. */
    public function boot(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        $k = $this->db->one("SELECT k.*, b.name AS branch_name, b.status AS branch_status FROM kiosks k JOIN branches b ON b.id = k.branch_id
            WHERE k.token_hash = ? AND k.revoked_at IS NULL", [hash('sha256', $token)]);
        if (!$k) {
            return null;
        }
        return $this->bootKiosk($k);
    }

    private function bootKiosk(array $k): ?array
    {
        $org = $this->db->one('SELECT * FROM organizations WHERE id = ?', [$k['organization_id']]);
        if (!$org || $org['status'] !== 'active' || $k['branch_status'] !== 'active') {
            return null;
        }
        app()->make(TenantContext::class)->set($org, [(int) $k['branch_id']], false, (int) $k['branch_id']);
        $k['org'] = $org;
        return $k;
    }

    public function touch(array $k): void
    {
        if (!$k['last_seen_at'] || strtotime($k['last_seen_at'] . ' UTC') < time() - 60) {
            $this->db->update('kiosks', ['last_seen_at' => Database::now()], ['id' => $k['id']]);
        }
    }

    /** Código vigente de la pantalla: una dirección firmada. */
    public function issue(array $k, ?int $now = null): array
    {
        $now ??= time();
        // Ventanas fijas: todas las pantallas abiertas muestran el mismo código y cambian a la vez.
        $slot = intdiv($now, (int) $k['qr_seconds']);
        $exp = ($slot + 1) * (int) $k['qr_seconds'];
        $code = $this->sign(pack('NNN', (int) $k['organization_id'], (int) $k['id'], $exp));
        return ['url' => url('/entrada?c=' . $code), 'expires_in' => $exp - $now, 'period' => (int) $k['qr_seconds']];
    }

    private function sign(string $data): string
    {
        return self::PREFIX . '.' . self::b64($data) . '.' . self::b64(substr(hash_hmac('sha256', $data, self::key(), true), 0, 16));
    }

    /** @return array{0:int,1:int,2:int}|null [org, kiosk, exp] */
    private function verify(string $code): ?array
    {
        $p = explode('.', $code);
        if (count($p) !== 3 || $p[0] !== self::PREFIX) {
            return null;
        }
        $data = self::unb64($p[1]);
        $sig = self::unb64($p[2]);
        if ($data === false || $sig === false || strlen($data) !== 12
            || !hash_equals(substr(hash_hmac('sha256', $data, self::key(), true), 0, 16), $sig)) {
            return null;
        }
        return array_values(unpack('Norg/Nkiosk/Nexp', $data));
    }

    /**
     * El socio abrió la dirección del QR en su celular.
     * Si el código está vigente regresa un "pase" firmado válido por PASS_TTL segundos para confirmar.
     */
    public function openFromPhone(string $code, ?int $now = null): array
    {
        $now ??= time();
        $v = $this->verify($code);
        if (!$v) {
            return ['ok' => false, 'error' => 'Este código no es válido. Escanea el código de la pantalla de recepción.'];
        }
        [$org, $kioskId, $exp] = $v;
        if ($exp + self::GRACE < $now) {
            return ['ok' => false, 'error' => 'El código ya cambió. Vuelve a escanear el código que aparece en la pantalla.'];
        }
        $k = $this->db->one("SELECT k.*, b.status AS branch_status, b.name AS branch_name FROM kiosks k JOIN branches b ON b.id = k.branch_id
            WHERE k.id = ? AND k.organization_id = ? AND k.revoked_at IS NULL", [$kioskId, $org]);
        $k = $k ? $this->bootKiosk($k) : null;
        if (!$k) {
            return ['ok' => false, 'error' => 'Esta pantalla de registro ya no está activa.'];
        }
        return ['ok' => true, 'kiosk' => $k, 'pass' => $this->sign(pack('NNN', $org, $kioskId, $now + self::PASS_TTL))];
    }

    /** Valida el pase al confirmar desde el celular. */
    public function fromPass(string $pass): ?array
    {
        $v = $this->verify($pass);
        if (!$v || $v[2] < time()) {
            return null;
        }
        $k = $this->db->one("SELECT k.*, b.status AS branch_status, b.name AS branch_name FROM kiosks k JOIN branches b ON b.id = k.branch_id
            WHERE k.id = ? AND k.organization_id = ? AND k.revoked_at IS NULL", [$v[1], $v[0]]);
        return $k ? $this->bootKiosk($k) : null;
    }

    /** Socios de la empresa con ese teléfono (últimos 10 dígitos de teléfono o WhatsApp). */
    public function membersByPhone(string $phone): array
    {
        $digits = substr(preg_replace('/\D/', '', $phone), -10);
        if (strlen($digits) !== 10) {
            throw new \DomainException('Escribe tu número de teléfono a 10 dígitos.');
        }
        return $this->t->all("SELECT id, first_name, last_name, member_number FROM members
            WHERE organization_id = :org AND status <> 'dropped'
              AND (RIGHT(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', ''), 10) = :p OR RIGHT(REGEXP_REPLACE(COALESCE(whatsapp, ''), '[^0-9]', ''), 10) = :p2)
            ORDER BY first_name LIMIT 6", ['p' => $digits, 'p2' => $digits]);
    }

    /**
     * Socio identificado en este teléfono: por el teléfono asociado (cookie gc_dev)
     * o por la credencial digital abierta antes (cookie gc_cred).
     */
    public function memberFromDevice(?string $credentialToken, int $orgId, ?string $deviceToken = null): ?array
    {
        if ($deviceToken && preg_match('/^[a-f0-9]{48}$/', $deviceToken)) {
            $m = $this->db->one("SELECT m.id, m.first_name, m.last_name, m.member_number, d.id AS device_id FROM member_devices d JOIN members m ON m.id = d.member_id
                WHERE d.token_hash = ? AND d.revoked_at IS NULL AND d.organization_id = ?", [hash('sha256', $deviceToken), $orgId]);
            if ($m) {
                $this->db->update('member_devices', ['last_used_at' => Database::now()], ['id' => $m['device_id']]);
                return $m;
            }
        }
        if (!$credentialToken || !preg_match('/^[a-f0-9]{48}$/', $credentialToken)) {
            return null;
        }
        return $this->db->one("SELECT m.id, m.first_name, m.last_name, m.member_number FROM member_access_links l JOIN members m ON m.id = l.member_id
            WHERE l.token_hash = ? AND l.revoked_at IS NULL AND l.organization_id = ?", [hash('sha256', $credentialToken), $orgId]);
    }

    /** Asocia este teléfono al socio. Regresa el secreto para la cookie (solo se guarda su hash). */
    public function linkDevice(int $orgId, int $memberId, string $userAgent): string
    {
        $token = bin2hex(random_bytes(24));
        $this->db->insert('member_devices', ['organization_id' => $orgId, 'member_id' => $memberId, 'token_hash' => hash('sha256', $token),
            'label' => self::deviceLabel($userAgent), 'created_at' => Database::now(), 'last_used_at' => Database::now()]);
        return $token;
    }

    /** "No soy yo": desasocia el teléfono. */
    public function unlinkDevice(?string $deviceToken): void
    {
        if ($deviceToken && preg_match('/^[a-f0-9]{48}$/', $deviceToken)) {
            $this->db->query('UPDATE member_devices SET revoked_at = ? WHERE token_hash = ? AND revoked_at IS NULL', [Database::now(), hash('sha256', $deviceToken)]);
        }
    }

    public static function deviceLabel(string $ua): string
    {
        $os = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone', str_contains($ua, 'iPad') => 'iPad', str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'Mac OS') => 'Mac', default => 'Teléfono',
        };
        $br = match (true) {
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet', str_contains($ua, 'Edg') => 'Edge', str_contains($ua, 'CriOS') || str_contains($ua, 'Chrome') => 'Chrome',
            str_contains($ua, 'Firefox') || str_contains($ua, 'FxiOS') => 'Firefox', str_contains($ua, 'Safari') => 'Safari', default => '',
        };
        return trim("$os $br");
    }

    /**
     * Registra la entrada (pantalla o celular). Si el teléfono es de varios socios regresa las opciones.
     * @param int|null $memberId elegido entre las opciones (debe pertenecer al mismo teléfono)
     */
    public function checkinByPhone(array $k, string $phone, ?int $memberId, string $method): array
    {
        $matches = $this->membersByPhone($phone);
        if (!$matches) {
            $this->access->recordAnonymous((int) $k['branch_id'], $method, 'No hay socio con el teléfono terminado en ' . substr(preg_replace('/\D/', '', $phone), -4), (int) $k['id']);
            return ['error' => 'No encontramos ese teléfono. Acude a recepción para registrarlo.'];
        }
        if ($memberId) {
            $matches = array_values(array_filter($matches, fn ($m) => (int) $m['id'] === $memberId));
            if (!$matches) {
                return ['error' => 'Selecciona tu nombre de la lista.'];
            }
        }
        if (count($matches) > 1) {
            return ['choose' => array_map(fn ($m) => ['id' => (int) $m['id'], 'name' => $m['first_name'] . ' ' . mb_substr((string) $m['last_name'], 0, 1) . '.'], $matches)];
        }
        return $this->checkinMember($k, (int) $matches[0]['id'], $method) + ['member_id' => (int) $matches[0]['id']];
    }

    public function checkinMember(array $k, int $memberId, string $method): array
    {
        return self::publicResult($this->access->checkinFrom($memberId, (int) $k['branch_id'], $method, (int) $k['id']));
    }

    /** Lo que se muestra en una pantalla pública: nombre de pila, semáforo y motivos. Sin saldo ni teléfono. */
    public static function publicResult(array $r): array
    {
        $m = $r['member'];
        // En pantallas públicas no se muestran motivos de rechazo (pueden incluir adeudos): se atienden en recepción.
        $reasons = $r['color'] === 'green' ? $r['reasons'] : ['Tu acceso necesita revisión. Pasa a recepción, por favor.'];
        return ['result' => $r['result'], 'color' => $r['color'], 'label' => $r['label'], 'reasons' => $reasons,
            'name' => $m ? explode(' ', trim($m['name']))[0] : null, 'plan' => $m['plan'] ?? null, 'ends_on' => $m['ends_on'] ?? null,
            'visits_left' => $m['visits_left'] ?? null, 'owes' => ($m['balance'] ?? 0) > 0];
    }

    /** Accesos recientes de la sucursal para mostrarlos en la pantalla (resultado de quien escaneó con su celular). */
    public function eventsSince(array $k, int $afterId): array
    {
        $rows = $this->t->all("SELECT e.id, e.result, e.reasons, e.member_id, m.first_name FROM access_events e LEFT JOIN members m ON m.id = e.member_id
            WHERE e.organization_id = :org AND e.branch_id = :b AND e.id > :after AND e.kiosk_id = :k AND e.method = 'self'
              AND e.created_at >= :since ORDER BY e.id LIMIT 10",
            ['b' => $k['branch_id'], 'after' => $afterId, 'k' => $k['id'], 'since' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $last = (int) $this->t->value('SELECT COALESCE(MAX(id), 0) FROM access_events WHERE organization_id = :org AND branch_id = :b', ['b' => $k['branch_id']]);
        $colors = ['granted' => 'green', 'authorized' => 'green', 'duplicate' => 'green', 'review' => 'yellow', 'denied' => 'red'];
        $labels = ['granted' => '¡Bienvenido!', 'authorized' => '¡Bienvenido!', 'duplicate' => 'Tu entrada ya estaba registrada', 'review' => 'Pasa a recepción', 'denied' => 'Pasa a recepción'];
        return ['last_id' => $last, 'events' => array_map(fn ($e) => ['id' => (int) $e['id'], 'color' => $colors[$e['result']], 'label' => $labels[$e['result']],
            'name' => $e['first_name'], 'reasons' => $colors[$e['result']] === 'green' ? array_values(array_filter(explode(' · ', (string) $e['reasons'])))
                : ['Tu acceso necesita revisión'], ], $rows)];
    }
}
