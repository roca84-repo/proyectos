<?php
declare(strict_types=1);

namespace App\Domain\Access;

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\Memberships\MembershipService;
use App\Domain\Tenancy\TenantDb;

/**
 * Control de acceso.
 *
 * QR dinámico: "GC1.<datos>.<firma>"
 *  - datos = empresa, credencial, vencimiento y un número aleatorio (sin nombre ni datos personales);
 *  - firma HMAC-SHA256 con una llave derivada de APP_KEY: no se puede falsificar ni alterar;
 *  - vence en QR_TTL segundos y cada QR solo se acepta una vez (tabla qr_token_uses);
 *  - revocar la credencial invalida al instante cualquier QR emitido.
 *
 * Flujo al escanear: identificar socio → membresía → vigencia → sucursal → accesos disponibles →
 * restricciones de horario → registrar el intento (siempre) → mostrar semáforo.
 */
final class AccessService
{
    public const QR_TTL = 45;
    public const PREFIX = 'GC1';

    public function __construct(private Database $db, private TenantDb $t, private MembershipService $ms)
    {
    }

    private static function key(): string
    {
        return hash_hmac('sha256', 'gymcontrol-qr-v1', (string) app()->config('key'), true);
    }

    private static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function unb64(string $s): string|false
    {
        return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }

    /** ¿La empresa muestra el QR de acceso en el portal del socio? (Configuración; apagado por defecto). */
    public static function qrEnabled(array $org): bool
    {
        return !empty((json_decode((string) ($org['settings'] ?? '{}'), true) ?: [])['member_qr']);
    }

    // ---------- Credencial digital ----------

    /** Crea (o reemplaza) la credencial del socio. Regresa el secreto en claro: solo se muestra una vez. */
    public function createLink(int $memberId): string
    {
        $m = $this->t->findOrFail('members', $memberId);
        $token = bin2hex(random_bytes(24));
        $this->db->transaction(function () use ($m, $token) {
            $this->t->query("UPDATE member_access_links SET revoked_at = :now WHERE organization_id = :org AND member_id = :m AND revoked_at IS NULL",
                ['now' => Database::now(), 'm' => $m['id']]);
            $this->t->insert('member_access_links', ['member_id' => $m['id'], 'token_hash' => hash('sha256', $token),
                'created_by' => auth()->id(), 'created_at' => Database::now()]);
        });
        app()->audit()->log('access.link_created', 'member', $memberId);
        return $token;
    }

    public function revokeLinks(int $memberId): void
    {
        $this->t->findOrFail('members', $memberId);
        $this->t->query('UPDATE member_access_links SET revoked_at = :now WHERE organization_id = :org AND member_id = :m AND revoked_at IS NULL',
            ['now' => Database::now(), 'm' => $memberId]);
        app()->audit()->log('access.link_revoked', 'member', $memberId);
    }

    public function activeLink(int $memberId): ?array
    {
        return $this->t->one('SELECT * FROM member_access_links WHERE organization_id = :org AND member_id = :m AND revoked_at IS NULL ORDER BY id DESC LIMIT 1', ['m' => $memberId]);
    }

    /** Página pública de la credencial (sin sesión). */
    public function linkByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        $l = $this->db->one("SELECT l.*, m.first_name, m.member_number, m.status AS member_status, o.name AS org_name, o.status AS org_status, o.logo_path
            FROM member_access_links l JOIN members m ON m.id = l.member_id JOIN organizations o ON o.id = l.organization_id
            WHERE l.token_hash = ? AND l.revoked_at IS NULL", [hash('sha256', $token)]);
        if (!$l || $l['org_status'] === 'cancelled') {
            return null;
        }
        return $l;
    }

    /** Emite un QR nuevo para la credencial. */
    public function issueQr(array $link, ?int $now = null): array
    {
        $exp = ($now ?? time()) + self::QR_TTL;
        $data = pack('NNN', (int) $link['organization_id'], (int) $link['id'], $exp) . random_bytes(8);
        $sig = substr(hash_hmac('sha256', $data, self::key(), true), 0, 16);
        $this->db->update('member_access_links', ['last_seen_at' => Database::now()], ['id' => $link['id']]);
        return ['code' => self::PREFIX . '.' . self::b64($data) . '.' . self::b64($sig), 'expires_in' => self::QR_TTL];
    }

    /** @return array{ok:bool, reason?:string, org?:int, link?:int, jti?:string, exp?:int} */
    public static function decode(string $code, ?int $now = null): array
    {
        $parts = explode('.', trim($code));
        if (count($parts) !== 3 || $parts[0] !== self::PREFIX) {
            return ['ok' => false, 'reason' => 'El código no es una credencial de este sistema'];
        }
        $data = self::unb64($parts[1]);
        $sig = self::unb64($parts[2]);
        if ($data === false || $sig === false || strlen($data) !== 20) {
            return ['ok' => false, 'reason' => 'Código ilegible'];
        }
        if (!hash_equals(substr(hash_hmac('sha256', $data, self::key(), true), 0, 16), $sig)) {
            return ['ok' => false, 'reason' => 'Código alterado o falso'];
        }
        $u = unpack('Norg/Nlink/Nexp', substr($data, 0, 12));
        if ($u['exp'] < ($now ?? time())) {
            return ['ok' => false, 'reason' => 'QR vencido: pide al socio que lo actualice en su teléfono', 'org' => $u['org']];
        }
        return ['ok' => true, 'org' => $u['org'], 'link' => $u['link'], 'exp' => $u['exp'], 'jti' => bin2hex(substr($data, 12, 8))];
    }

    // ---------- Validación ----------

    /**
     * Escaneo de QR en recepción o desde un dispositivo (API). Siempre registra el intento.
     * @return array resultado listo para mostrar
     */
    public function scan(string $code, int $branchId, string $method = 'qr', ?int $apiTokenId = null): array
    {
        $d = self::decode($code);
        if (!$d['ok']) {
            return $this->record(null, $branchId, $method, 'denied', [$d['reason']], $apiTokenId);
        }
        if ((int) $d['org'] !== tenant()->id()) {
            return $this->record(null, $branchId, $method, 'denied', ['La credencial pertenece a otra empresa'], $apiTokenId);
        }
        $link = $this->t->one('SELECT * FROM member_access_links WHERE id = :id AND organization_id = :org', ['id' => $d['link']]);
        if (!$link || $link['revoked_at']) {
            return $this->record($link ? (int) $link['member_id'] : null, $branchId, $method, 'denied', ['Credencial revocada: genera una nueva'], $apiTokenId);
        }
        try {
            $this->db->insert('qr_token_uses', ['jti' => $d['jti'], 'organization_id' => tenant()->id(), 'member_id' => $link['member_id'],
                'used_at' => Database::now(), 'expires_at' => gmdate('Y-m-d H:i:s', $d['exp'])]);
        } catch (\PDOException) {
            return $this->record((int) $link['member_id'], $branchId, $method, 'denied', ['Este QR ya se utilizó: pide al socio que muestre el código actualizado'], $apiTokenId);
        }
        return $this->evaluateAndRecord((int) $link['member_id'], $branchId, $method, $apiTokenId);
    }

    /** Entrada registrada por recepción tras buscar al socio (sin QR). */
    public function checkin(int $memberId, int $branchId): array
    {
        $this->t->findOrFail('members', $memberId);
        return $this->evaluateAndRecord($memberId, $branchId, 'manual', null);
    }

    /** Consulta sin registrar (vista previa en recepción). */
    public function preview(int $memberId, int $branchId): array
    {
        $access = $this->ms->accessRight($memberId, $branchId);
        return $this->present($memberId, $access['color'] === 'green' ? 'granted' : ($access['color'] === 'yellow' ? 'review' : 'denied'), $access['reasons'], null, false);
    }

    /** Acceso manual autorizado por un supervisor pese a un semáforo amarillo o rojo. */
    public function authorize(int $memberId, int $branchId, string $reason): array
    {
        if (!can('access.authorize')) {
            throw new HttpException(403, 'No tienes permiso para autorizar accesos.');
        }
        $member = $this->t->findOrFail('members', $memberId);
        if ($member['status'] === 'dropped') {
            throw new \DomainException('El socio está dado de baja; no se puede autorizar su acceso.');
        }
        $access = $this->ms->accessRight($memberId, $branchId);
        $res = $this->db->transaction(function () use ($memberId, $branchId, $access, $reason) {
            $mm = $access['membership'];
            if ($mm && $mm['access_limit'] !== null) {
                $this->consumeVisit((int) $mm['id']);
            }
            return $this->record($memberId, $branchId, 'manual', 'authorized', array_merge(['Autorizado: ' . $reason], $access['reasons']), null, $mm ? (int) $mm['id'] : null);
        });
        app()->audit()->log('access.manual_authorized', 'member', $memberId, null, ['reason' => $reason, 'semaforo' => $access['color'], 'motivos' => $access['reasons']]);
        return $res;
    }

    /** Entrada desde la pantalla de registro (teléfono tecleado o celular del socio). */
    public function checkinFrom(int $memberId, int $branchId, string $method, int $kioskId): array
    {
        $this->t->findOrFail('members', $memberId);
        return $this->evaluateAndRecord($memberId, $branchId, $method, null, $kioskId);
    }

    /** Intento fallido sin socio identificado (por ejemplo, teléfono no registrado). */
    public function recordAnonymous(int $branchId, string $method, string $reason, ?int $kioskId = null): void
    {
        $this->record(null, $branchId, $method, 'denied', [$reason], null, null, $kioskId);
    }

    private function evaluateAndRecord(int $memberId, int $branchId, string $method, ?int $apiTokenId, ?int $kioskId = null): array
    {
        return $this->db->transaction(function () use ($memberId, $branchId, $method, $apiTokenId, $kioskId) {
            // Bloquea al socio: dos escaneos simultáneos no consumen dos visitas.
            $this->t->one('SELECT id FROM members WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $memberId]);
            $access = $this->ms->accessRight($memberId, $branchId);
            $mm = $access['membership'];
            if ($access['color'] !== 'green') {
                return $this->record($memberId, $branchId, $method, $access['color'] === 'yellow' ? 'review' : 'denied', $access['reasons'], $apiTokenId, $mm ? (int) $mm['id'] : null, $kioskId);
            }
            $window = $this->duplicateMinutes();
            $last = $window === 0 ? null : $this->t->value("SELECT MAX(created_at) FROM access_events WHERE organization_id = :org AND member_id = :m AND branch_id = :b
                AND result IN ('granted','authorized') AND created_at >= :since", ['m' => $memberId, 'b' => $branchId,
                'since' => gmdate('Y-m-d H:i:s', time() - $window * 60)]);
            if ($last) {
                return $this->record($memberId, $branchId, $method, 'duplicate', ['Ya registró su entrada a las ' . local_dt($last, 'H:i') . '; no se descuenta otra visita'], $apiTokenId, $mm ? (int) $mm['id'] : null, $kioskId);
            }
            if ($mm && $mm['access_limit'] !== null) {
                $this->consumeVisit((int) $mm['id']);
            }
            $reasons = $access['reasons'];
            if ($mm && $mm['access_limit'] !== null) {
                $left = (int) $this->t->value('SELECT access_limit - accesses_used FROM member_memberships WHERE id = :id AND organization_id = :org', ['id' => $mm['id']]);
                $reasons = array_values(array_filter($reasons, fn ($r) => !str_contains($r, 'visita')));
                $reasons[] = "Le quedan $left visita(s)";
            }
            $res = $this->record($memberId, $branchId, $method, 'granted', $reasons, $apiTokenId, $mm ? (int) $mm['id'] : null, $kioskId);
            // Si tiene una clase reservada por empezar en esta sucursal, queda marcada su asistencia.
            try {
                if ($bk = app()->make(\App\Domain\Classes\ClassService::class)->autoAttend($memberId, $branchId)) {
                    $res['class_attended'] = $bk;
                }
            } catch (\Throwable $e) {
                // La entrada al gimnasio no depende de la clase.
                if (!$e instanceof \DomainException) {
                    app()->log('autoAttend: ' . $e->getMessage());
                }
            }
            app()->make(\App\Domain\Loyalty\LoyaltyService::class)->onVisit(tenant()->id(), $memberId, today_local());
            return $res;
        });
    }

    private function consumeVisit(int $membershipId): void
    {
        $mm = $this->t->one('SELECT access_limit, accesses_used FROM member_memberships WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $membershipId]);
        if ($mm['access_limit'] !== null && (int) $mm['accesses_used'] < (int) $mm['access_limit']) {
            $this->t->update('member_memberships', ['accesses_used' => (int) $mm['accesses_used'] + 1, 'updated_at' => Database::now()], ['id' => $membershipId]);
        }
    }

    private function duplicateMinutes(): int
    {
        $s = json_decode((string) (tenant()->organization()['settings'] ?? '{}'), true) ?: [];
        return max(0, min(240, (int) ($s['duplicate_entry_minutes'] ?? 10)));
    }

    private function record(?int $memberId, int $branchId, string $method, string $result, array $reasons, ?int $apiTokenId, ?int $membershipId = null, ?int $kioskId = null): array
    {
        $this->t->insert('access_events', ['branch_id' => $branchId, 'member_id' => $memberId, 'member_membership_id' => $membershipId,
            'method' => $method, 'result' => $result, 'reasons' => mb_substr(implode(' · ', $reasons), 0, 500),
            'user_id' => auth()->id(), 'api_token_id' => $apiTokenId, 'kiosk_id' => $kioskId, 'created_at' => Database::now()]);
        return $this->present($memberId, $result, $reasons, $membershipId, true);
    }

    /** Respuesta para la pantalla de recepción y la API. No expone datos personales de más. */
    private function present(?int $memberId, string $result, array $reasons, ?int $membershipId, bool $recorded): array
    {
        $color = ['granted' => 'green', 'authorized' => 'green', 'duplicate' => 'green', 'review' => 'yellow', 'denied' => 'red'][$result];
        $label = ['granted' => 'Acceso autorizado', 'authorized' => 'Acceso autorizado manualmente', 'duplicate' => 'Entrada ya registrada',
            'review' => 'Requiere revisión', 'denied' => 'Acceso rechazado'][$result];
        $out = ['result' => $result, 'color' => $color, 'label' => $label, 'reasons' => array_values($reasons), 'recorded' => $recorded, 'member' => null];
        if ($memberId) {
            $m = $this->t->one('SELECT id, member_number, first_name, last_name, photo_path, status FROM members WHERE id = :id AND organization_id = :org', ['id' => $memberId]);
            $mm = $this->t->one("SELECT mm.ends_on, mm.access_limit, mm.accesses_used, p.name AS plan FROM member_memberships mm JOIN membership_plans p ON p.id = mm.membership_plan_id
                WHERE mm.organization_id = :org AND mm.member_id = :m AND mm.status IN ('active','frozen','expired') ORDER BY mm.ends_on DESC LIMIT 1", ['m' => $memberId]);
            $owed = (float) $this->t->value("SELECT COALESCE(SUM(balance), 0) FROM receivables WHERE organization_id = :org AND member_id = :m AND status IN ('pending','partial')", ['m' => $memberId]);
            $out['member'] = [
                'id' => (int) $m['id'], 'number' => (int) $m['member_number'], 'name' => $m['first_name'] . ' ' . $m['last_name'],
                'status' => label('member_status', $m['status']), 'photo' => $m['photo_path'] ? url("/app/members/{$m['id']}/photo") : null,
                'plan' => $mm['plan'] ?? null, 'ends_on' => isset($mm['ends_on']) ? local_date($mm['ends_on']) : null,
                'visits_left' => isset($mm['access_limit']) && $mm['access_limit'] !== null ? (int) $mm['access_limit'] - (int) $mm['accesses_used'] : null,
                'balance' => $owed, 'balance_text' => money($owed),
            ];
        }
        return $out;
    }

    /** Limpieza diaria de QR usados ya vencidos. */
    public static function cleanup(Database $db): void
    {
        $db->query('DELETE FROM qr_token_uses WHERE expires_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
    }
}
