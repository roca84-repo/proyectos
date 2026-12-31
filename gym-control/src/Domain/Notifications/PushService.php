<?php
declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Core\Database;
use App\Support\HttpClient;

/**
 * Notificaciones push del navegador (Windows, Android, Mac) para el personal del gimnasio.
 *
 * Se usa Web Push con VAPID y sin contenido cifrado: el servidor solo "toca" al navegador y el
 * service worker pide el aviso pendiente a /push/pending identificándose con su propio endpoint
 * (una URL secreta que solo conocen el navegador y este servidor).
 */
final class PushService
{
    public const DEFAULTS = ['enabled' => true, 'hour' => 8, 'days' => 3, 'expiring' => true, 'birthdays' => true, 'inbox' => true];

    /** @param string $subject URL del sitio (contacto VAPID que piden Google, Microsoft y Mozilla). */
    public function __construct(private Database $db, private HttpClient $http, private string $keyFile, private string $subject)
    {
    }

    // ---------------------------------------------------------------- llaves VAPID

    /** Llave pública VAPID (base64url, 65 bytes sin comprimir) que usa el navegador al suscribirse. */
    public function publicKey(): string
    {
        $d = openssl_pkey_get_details($this->privateKey());
        return self::b64("\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT));
    }

    private function privateKey(): \OpenSSLAsymmetricKey
    {
        if (!is_file($this->keyFile)) {
            $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
            openssl_pkey_export($k, $pem);
            @mkdir(dirname($this->keyFile), 0700, true);
            file_put_contents($this->keyFile, $pem, LOCK_EX);
            @chmod($this->keyFile, 0600);
        }
        return openssl_pkey_get_private((string) file_get_contents($this->keyFile)) ?: throw new \RuntimeException('Llave VAPID inválida.');
    }

    private function vapidHeader(string $endpoint): string
    {
        $p = parse_url($endpoint);
        $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        $data = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.'
            . self::b64(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $this->subject], JSON_UNESCAPED_SLASHES));
        openssl_sign($data, $der, $this->privateKey(), OPENSSL_ALGO_SHA256);
        return 'vapid t=' . $data . '.' . self::b64(self::derToRaw($der)) . ', k=' . $this->publicKey();
    }

    /** Firma ECDSA en DER → r||s de 64 bytes (formato JWT ES256). */
    public static function derToRaw(string $der): string
    {
        $pos = 2 + (ord($der[1]) & 0x80 ? ord($der[1]) & 0x7f : 0);
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$pos + 1]);
            $out .= str_pad(ltrim(substr($der, $pos + 2, $len), "\0"), 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }
        return $out;
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    // ---------------------------------------------------------------- suscripciones

    public function subscribe(int $orgId, int $userId, string $endpoint, string $userAgent): void
    {
        if (!preg_match('#^https://[a-z0-9.-]+(:\d+)?/#i', $endpoint) || strlen($endpoint) > 1000) {
            throw new \DomainException('El navegador entregó una suscripción inválida.');
        }
        $now = Database::now();
        $hash = hash('sha256', $endpoint);
        $id = $this->db->value('SELECT id FROM push_subscriptions WHERE endpoint_hash = ?', [$hash]);
        $row = ['organization_id' => $orgId, 'user_id' => $userId, 'endpoint' => $endpoint, 'user_agent' => mb_substr($userAgent, 0, 255),
            'last_error' => null, 'updated_at' => $now];
        if ($id) {
            $this->db->update('push_subscriptions', $row, ['id' => $id]);
        } else {
            $this->db->insert('push_subscriptions', $row + ['endpoint_hash' => $hash, 'created_at' => $now]);
        }
    }

    public function unsubscribe(int $userId, string $endpoint): void
    {
        $this->db->query('DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?', [$userId, hash('sha256', $endpoint)]);
    }

    /** @return list<array<string,mixed>> Equipos del usuario con avisos activos. */
    public function devices(int $orgId, int $userId): array
    {
        return $this->db->all('SELECT id, user_agent, created_at, last_success_at, last_error FROM push_subscriptions WHERE organization_id = ? AND user_id = ? ORDER BY id DESC',
            [$orgId, $userId]);
    }

    public function removeDevice(int $orgId, int $userId, int $id): void
    {
        $this->db->query('DELETE FROM push_subscriptions WHERE id = ? AND organization_id = ? AND user_id = ?', [$id, $orgId, $userId]);
    }

    // ---------------------------------------------------------------- ajustes del gimnasio

    public function settings(int $orgId): array
    {
        $s = json_decode((string) $this->db->value('SELECT settings FROM organizations WHERE id = ?', [$orgId]), true) ?: [];
        return array_merge(self::DEFAULTS + ['last_digest' => null], array_intersect_key($s['push'] ?? [], self::DEFAULTS + ['last_digest' => null]));
    }

    public function saveSettings(int $orgId, array $d): void
    {
        $this->db->transaction(function () use ($orgId, $d) {
            $s = json_decode((string) $this->db->value('SELECT settings FROM organizations WHERE id = ? FOR UPDATE', [$orgId]), true) ?: [];
            $s['push'] = ['enabled' => !empty($d['enabled']), 'hour' => max(5, min(22, (int) ($d['hour'] ?? 8))), 'days' => max(0, min(15, (int) ($d['days'] ?? 3))),
                'expiring' => !empty($d['expiring']), 'birthdays' => !empty($d['birthdays']), 'inbox' => !empty($d['inbox']), 'last_digest' => $s['push']['last_digest'] ?? null];
            $this->db->update('organizations', ['settings' => json_encode($s, JSON_UNESCAPED_UNICODE), 'updated_at' => Database::now()], ['id' => $orgId]);
        });
    }

    // ---------------------------------------------------------------- resumen diario

    /** Arma los avisos del día: mensualidades que vencen de hoy a N días y cumpleaños de hoy. */
    public function digest(int $orgId, string $today): array
    {
        $cfg = $this->settings($orgId);
        $out = [];
        if ($cfg['expiring']) {
            $until = (new \DateTimeImmutable($today))->modify('+' . (int) $cfg['days'] . ' days')->format('Y-m-d');
            $rows = $this->db->all("SELECT mm.member_id, m.first_name, m.last_name, MIN(mm.ends_on) AS ends_on FROM member_memberships mm JOIN members m ON m.id = mm.member_id
                WHERE mm.organization_id = ? AND mm.status IN ('active','expired') AND mm.ends_on BETWEEN ? AND ? AND m.status NOT IN ('dropped','suspended')
                AND NOT EXISTS (SELECT 1 FROM member_memberships n WHERE n.organization_id = mm.organization_id AND n.member_id = mm.member_id
                    AND n.id <> mm.id AND n.status IN ('active','frozen') AND (n.ends_on IS NULL OR n.ends_on > mm.ends_on))
                GROUP BY mm.member_id, m.first_name, m.last_name ORDER BY ends_on, m.first_name LIMIT 200", [$orgId, $today, $until]);
            if ($rows) {
                $t0 = new \DateTimeImmutable($today);
                $groups = [];
                foreach ($rows as $r) {
                    $d = (int) $t0->diff(new \DateTimeImmutable($r['ends_on']))->format('%a');
                    $groups[$d === 0 ? 'Hoy' : ($d === 1 ? 'Mañana' : "En $d días")][] = self::name($r);
                }
                $n = count($rows);
                $out[] = ['tag' => 'vencimientos', 'url' => '/app/notices?tipo=por_vencer&dias=' . max(1, (int) $cfg['days']),
                    'title' => $n === 1 ? '1 mensualidad por vencer' : "$n mensualidades por vencer", 'body' => self::lines($groups)];
            }
        }
        if ($cfg['birthdays']) {
            $rows = $this->db->all("SELECT first_name, last_name FROM members WHERE organization_id = ? AND status IN ('active','expired') AND birth_date IS NOT NULL
                AND MONTH(birth_date) = ? AND DAY(birth_date) = ? ORDER BY first_name LIMIT 100", [$orgId, (int) substr($today, 5, 2), (int) substr($today, 8, 2)]);
            if ($rows) {
                $names = array_map([self::class, 'name'], $rows);
                $out[] = ['tag' => 'cumpleanos', 'url' => '/app/notices?tipo=cumple',
                    'title' => count($rows) === 1 ? 'Hoy cumple años 1 socio 🎂' : 'Hoy cumplen años ' . count($rows) . ' socios 🎂', 'body' => self::join($names, 8)];
            }
        }
        return $out;
    }

    private static function name(array $r): string
    {
        $last = trim((string) $r['last_name']);
        return trim($r['first_name'] . ($last !== '' ? ' ' . mb_substr($last, 0, 1) . '.' : ''));
    }

    private static function join(array $names, int $max): string
    {
        $more = count($names) - $max;
        return implode(', ', array_slice($names, 0, $max)) . ($more > 0 ? " y $more más" : '');
    }

    private static function lines(array $groups): string
    {
        $l = [];
        foreach ($groups as $when => $names) {
            $l[] = $when . ': ' . self::join($names, 5);
        }
        return implode("\n", $l);
    }

    /** Lo llama el cron: envía el resumen una vez al día, a partir de la hora elegida (hora del gimnasio). */
    public function runDaily(int $orgId, string $timezone, ?\DateTimeImmutable $now = null): int
    {
        $cfg = $this->settings($orgId);
        $local = ($now ?? new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone($timezone ?: 'America/Mexico_City'));
        $today = $local->format('Y-m-d');
        if (!$cfg['enabled'] || (int) $local->format('G') < (int) $cfg['hour'] || ($cfg['last_digest'] ?? null) === $today) {
            return 0;
        }
        $this->markDigest($orgId, $today);
        $items = $this->digest($orgId, $today);
        return $items ? $this->queue($orgId, $items) : 0;
    }

    private function markDigest(int $orgId, string $today): void
    {
        $this->db->transaction(function () use ($orgId, $today) {
            $s = json_decode((string) $this->db->value('SELECT settings FROM organizations WHERE id = ? FOR UPDATE', [$orgId]), true) ?: [];
            $s['push'] = array_merge(self::DEFAULTS, $s['push'] ?? [], ['last_digest' => $today]);
            $this->db->update('organizations', ['settings' => json_encode($s, JSON_UNESCAPED_UNICODE)], ['id' => $orgId]);
        });
    }

    /** Deja los avisos pendientes para cada equipo del gimnasio y despierta a los navegadores. Devuelve a cuántos llegó. */
    public function queue(int $orgId, array $items, ?int $onlyUser = null, ?array $users = null, int $timeout = 15): int
    {
        $p = [$orgId];
        $extra = '';
        if ($onlyUser !== null) {
            $users = [$onlyUser];
        }
        if ($users !== null) {
            if (!$users) {
                return 0;
            }
            $extra = ' AND s.user_id IN (' . implode(',', array_map('intval', $users)) . ')';
        }
        $subs = $this->db->all("SELECT s.id, s.endpoint FROM push_subscriptions s JOIN users u ON u.id = s.user_id
            WHERE s.organization_id = ? AND u.organization_id = s.organization_id AND u.status = 'active'" . $extra, $p);
        $now = Database::now();
        $ok = 0;
        foreach ($subs as $s) {
            foreach ($items as $it) {
                $this->db->insert('push_notifications', ['subscription_id' => $s['id'], 'tag' => $it['tag'], 'title' => mb_substr($it['title'], 0, 120),
                    'body' => mb_substr($it['body'], 0, 1000), 'url' => $it['url'], 'created_at' => $now]);
            }
            $ok += (int) $this->ping((int) $s['id'], (string) $s['endpoint'], $timeout);
        }
        return $ok;
    }

    /**
     * Aviso al instante de mensajes nuevos en la Bandeja de WhatsApp, a quien tenga permiso de ver comunicaciones.
     * @param list<int> $chatIds conversaciones que recibieron mensajes
     */
    public function notifyInbox(int $orgId, array $chatIds): int
    {
        $chatIds = array_values(array_unique(array_map('intval', $chatIds)));
        if (!$chatIds || !$this->settings($orgId)['inbox']) {
            return 0;
        }
        $gate = new \App\Domain\Identity\Gate($this->db);
        $users = [];
        foreach ($this->db->all("SELECT DISTINCT u.* FROM push_subscriptions s JOIN users u ON u.id = s.user_id
            WHERE s.organization_id = ? AND u.organization_id = s.organization_id AND u.status = 'active'", [$orgId]) as $u) {
            if ($gate->allows($u, 'communications.view')) {
                $users[] = (int) $u['id'];
            }
        }
        if (!$users) {
            return 0;
        }
        $items = [];
        foreach ($chatIds as $id) {
            $c = $this->db->one("SELECT c.id, c.wa_id, c.contact_name, c.unread, c.last_preview, CONCAT(m.first_name, ' ', m.last_name) AS member_name
                FROM whatsapp_chats c LEFT JOIN members m ON m.id = c.member_id WHERE c.organization_id = ? AND c.id = ?", [$orgId, $id]);
            if (!$c) {
                continue;
            }
            $who = trim((string) ($c['member_name'] ?: $c['contact_name'])) ?: '+' . $c['wa_id'];
            $n = (int) $c['unread'];
            $items[] = ['tag' => 'wa-' . $c['id'], 'url' => '/app/inbox?chat=' . $c['id'] . '#fin', 'title' => 'WhatsApp · ' . mb_substr($who, 0, 60),
                'body' => ($n > 1 ? "$n mensajes sin leer\n" : '') . mb_substr((string) $c['last_preview'], 0, 200)];
        }
        return $items ? $this->queue($orgId, $items, null, $users, 5) : 0;
    }

    private function ping(int $subId, string $endpoint, int $timeout = 15): bool
    {
        $r = $this->http->request('POST', $endpoint, ['Authorization' => $this->vapidHeader($endpoint), 'TTL' => '86400', 'Urgency' => 'high',
            'Content-Length' => '0'], null, $timeout);
        if ($r['status'] >= 200 && $r['status'] < 300) {
            $this->db->update('push_subscriptions', ['last_success_at' => Database::now(), 'last_error' => null], ['id' => $subId]);
            return true;
        }
        if (in_array($r['status'], [404, 410], true)) {
            $this->db->query('DELETE FROM push_subscriptions WHERE id = ?', [$subId]); // el navegador ya no la usa
            return false;
        }
        $this->db->update('push_subscriptions', ['last_error' => mb_substr(trim($r['status'] . ' ' . ($r['error'] ?? '') . ' ' . substr($r['body'], 0, 200)), 0, 300)], ['id' => $subId]);
        return false;
    }

    /** Lo pide el service worker al despertar: entrega (una sola vez) los avisos de ese equipo. */
    public function pending(string $endpoint): array
    {
        $sub = $this->db->value('SELECT id FROM push_subscriptions WHERE endpoint_hash = ?', [hash('sha256', $endpoint)]);
        if (!$sub) {
            return [];
        }
        $rows = $this->db->all('SELECT id, tag, title, body, url FROM push_notifications WHERE subscription_id = ? AND delivered_at IS NULL
            AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY) ORDER BY id LIMIT 10', [$sub]);
        if ($rows) {
            $this->db->query('UPDATE push_notifications SET delivered_at = UTC_TIMESTAMP() WHERE id IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ')');
        }
        return array_map(fn ($r) => ['tag' => $r['tag'], 'title' => $r['title'], 'body' => $r['body'], 'url' => $r['url']], $rows);
    }

    public function cleanup(): void
    {
        $this->db->query('DELETE FROM push_notifications WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)');
    }
}
