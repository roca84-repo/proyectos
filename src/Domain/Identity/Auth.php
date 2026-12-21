<?php
declare(strict_types=1);

namespace App\Domain\Identity;

use App\Core\Crypto;
use App\Core\Database;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Totp;

/**
 * Autenticación del personal y superadministradores.
 * Estados de sesión: auth.pending (contraseña correcta, falta MFA) → auth.user_id (dentro).
 */
final class Auth
{
    public const OK = 'ok';
    public const MFA = 'mfa';
    public const INVALID = 'invalid';
    public const LOCKED = 'locked';
    public const THROTTLED = 'throttled';

    private ?array $user = null;
    private bool $loaded = false;

    public function __construct(
        private Database $db,
        private RateLimiter $limiter,
        private Crypto $crypto,
    ) {
    }

    public function id(): ?int
    {
        $u = $this->user();
        return $u ? (int) $u['id'] : null;
    }

    public function user(): ?array
    {
        if (!$this->loaded) {
            $this->loaded = true;
            $id = session()->get('auth.user_id');
            if ($id) {
                $u = $this->db->one('SELECT * FROM users WHERE id = ?', [(int) $id]);
                // Si se cambió la contraseña en otro lado, esta sesión deja de ser válida.
                if ($u && $u['status'] === 'active' && session()->get('auth.pwd') === self::pwdFingerprint($u)) {
                    $this->user = $u;
                } else {
                    session()->invalidate();
                }
            }
        }
        return $this->user;
    }

    /**
     * Procesos sin sesión (webhooks de pago, tareas programadas): actúan a nombre de un usuario de la empresa
     * para que la bitácora y los registros (quién cobró) tengan responsable. Nunca se usa desde una petición web.
     */
    public function actingAs(?array $user): void
    {
        $this->loaded = true;
        $this->user = $user;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function refresh(): void
    {
        $this->loaded = false;
        $this->user = null;
    }

    /** @return array{0: string, 1: ?int} [resultado, segundos de espera] */
    public function attempt(string $email, string $password, Request $req): array
    {
        $email = mb_strtolower(trim($email));
        $cfg = app()->config('security');
        $key = 'login|' . $email . '|' . $req->ip();
        if ($this->limiter->tooManyAttempts($key, $cfg['login_max_per_minute'])) {
            $this->record($email, $req, null, false, 'throttled');
            return [self::THROTTLED, $this->limiter->availableIn($key)];
        }
        $this->limiter->hit($key, 60);

        $user = $this->db->one('SELECT * FROM users WHERE email = ?', [$email]);
        if (!$user) {
            static $dummy = null;
            $dummy ??= password_hash('dummy-password', PASSWORD_BCRYPT, ['cost' => 12]);
            password_verify($password, $dummy); // mismo tiempo de respuesta exista o no la cuenta
            $this->record($email, $req, null, false, 'unknown');
            return [self::INVALID, null];
        }
        if ($user['locked_until'] && strtotime($user['locked_until'] . ' UTC') > time()) {
            $this->record($email, $req, (int) $user['id'], false, 'locked');
            return [self::LOCKED, strtotime($user['locked_until'] . ' UTC') - time()];
        }
        if (!password_verify($password, $user['password'])) {
            $fails = (int) $user['failed_login_count'] + 1;
            $lock = $fails >= $cfg['lockout_after'] ? gmdate('Y-m-d H:i:s', time() + $cfg['lockout_minutes'] * 60) : null;
            $this->db->update('users', ['failed_login_count' => $lock ? 0 : $fails, 'locked_until' => $lock], ['id' => $user['id']]);
            $this->record($email, $req, (int) $user['id'], false, 'bad_password');
            if ($lock) {
                app()->audit()->log('auth.locked', 'user', $user['id'], null, ['until' => $lock],
                    organizationId: $user['organization_id'] ? (int) $user['organization_id'] : null, userId: (int) $user['id']);
                return [self::LOCKED, $cfg['lockout_minutes'] * 60];
            }
            return [self::INVALID, null];
        }
        if ($user['status'] !== 'active' || !$this->organizationAllowsLogin($user)) {
            $this->record($email, $req, (int) $user['id'], false, 'disabled');
            return [self::INVALID, null];
        }
        $this->limiter->clear($key);
        if (password_needs_rehash($user['password'], PASSWORD_BCRYPT, ['cost' => 12])) {
            $this->db->update('users', ['password' => self::hashPassword($password)], ['id' => $user['id']]);
        }
        if ($user['mfa_enabled_at']) {
            session()->regenerate();
            session()->put('auth.pending', ['id' => (int) $user['id'], 'at' => time()]);
            return [self::MFA, null];
        }
        $this->completeLogin($user, $req);
        return [self::OK, null];
    }

    /** Segundo paso: código TOTP o código de recuperación. */
    public function attemptMfa(string $code, Request $req): bool
    {
        $pending = session()->get('auth.pending');
        if (!$pending || $pending['at'] < time() - 300) {
            session()->forget('auth.pending');
            return false;
        }
        $key = 'mfa|' . $pending['id'];
        if ($this->limiter->tooManyAttempts($key, 5)) {
            return false;
        }
        $user = $this->db->one('SELECT * FROM users WHERE id = ?', [$pending['id']]);
        if (!$user || !$user['mfa_enabled_at'] || $user['status'] !== 'active') {
            return false;
        }
        $code = trim($code);
        $ok = false;
        $step = Totp::verify($this->crypto->decrypt($user['mfa_secret']), $code, null, $user['mfa_last_step'] !== null ? (int) $user['mfa_last_step'] : null);
        if ($step !== null) {
            $this->db->update('users', ['mfa_last_step' => $step], ['id' => $user['id']]);
            $ok = true;
        } elseif (preg_match('/^[A-Za-z0-9]{5}-[A-Za-z0-9]{5}$/', $code)) {
            $ok = $this->consumeRecoveryCode($user, $code);
        }
        if (!$ok) {
            $this->limiter->hit($key, 300);
            $this->record($user['email'], $req, (int) $user['id'], false, 'mfa_failed');
            return false;
        }
        $this->limiter->clear($key);
        session()->forget('auth.pending');
        $this->completeLogin($user, $req);
        return true;
    }

    private function consumeRecoveryCode(array $user, string $code): bool
    {
        $hashes = json_decode($this->crypto->decrypt((string) $user['mfa_recovery_codes']), true) ?: [];
        foreach ($hashes as $i => $h) {
            if (password_verify(strtoupper($code), $h)) {
                unset($hashes[$i]);
                $this->db->update('users', ['mfa_recovery_codes' => $this->crypto->encrypt(json_encode(array_values($hashes)))], ['id' => $user['id']]);
                app()->audit()->log('auth.mfa_recovery_used', 'user', $user['id'], null, ['remaining' => count($hashes)],
                    organizationId: $user['organization_id'] ? (int) $user['organization_id'] : null, userId: (int) $user['id']);
                return true;
            }
        }
        return false;
    }

    private function completeLogin(array $user, Request $req): void
    {
        session()->regenerate();
        session()->put('auth.user_id', (int) $user['id']);
        session()->put('auth.pwd', self::pwdFingerprint($user));
        session()->put('_token', bin2hex(random_bytes(32)));
        $this->db->update('users', [
            'failed_login_count' => 0, 'locked_until' => null,
            'last_login_at' => Database::now(), 'last_login_ip' => $req->ip(),
        ], ['id' => $user['id']]);
        $this->record($user['email'], $req, (int) $user['id'], true, null);
        $this->refresh();
        app()->audit()->log('auth.login', 'user', $user['id'],
            organizationId: $user['organization_id'] ? (int) $user['organization_id'] : null, userId: (int) $user['id']);
    }

    public function logout(): void
    {
        $u = $this->user();
        if ($u) {
            app()->audit()->log('auth.logout', 'user', $u['id'],
                organizationId: $u['organization_id'] ? (int) $u['organization_id'] : null, userId: (int) $u['id']);
        }
        $this->db->query('DELETE FROM sessions WHERE id = ?', [session()->id()]);
        session()->invalidate();
        $this->refresh();
    }

    private function organizationAllowsLogin(array $user): bool
    {
        if ($user['is_superadmin']) {
            return true;
        }
        $status = $this->db->value('SELECT status FROM organizations WHERE id = ?', [$user['organization_id']]);
        return $status !== 'cancelled'; // suspendidas pueden entrar a ver su suscripción y soporte
    }

    private function record(string $email, Request $req, ?int $userId, bool $ok, ?string $reason): void
    {
        $this->db->insert('login_attempts', [
            'email' => mb_substr($email, 0, 190), 'ip' => $req->ip(), 'user_id' => $userId,
            'success' => $ok ? 1 : 0, 'reason' => $reason, 'created_at' => Database::now(),
        ]);
    }

    /**
     * ¿Debe este usuario usar verificación en dos pasos? Es configurable:
     *  - superadministradores: ajuste de la plataforma (Panel SaaS → Ajustes);
     *  - personal del gimnasio: la empresa la activa en Configuración y aplica a los roles marcados.
     * Quien no está obligado puede activarla voluntariamente en «Mi cuenta».
     */
    public function mfaRequired(array $user): bool
    {
        if ($user['is_superadmin']) {
            return $this->db->value("SELECT value FROM platform_settings WHERE name = 'superadmin_mfa'") === '1';
        }
        $settings = json_decode((string) $this->db->value('SELECT settings FROM organizations WHERE id = ?', [$user['organization_id']]), true) ?: [];
        if (empty($settings['require_mfa'])) {
            return false;
        }
        return (bool) $this->db->value(
            'SELECT 1 FROM role_user ru JOIN roles r ON r.id = ru.role_id WHERE ru.user_id = ? AND r.requires_mfa = 1 LIMIT 1',
            [$user['id']]
        );
    }

    public static function hashPassword(string $plain): string
    {
        return password_hash($plain, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    public static function pwdFingerprint(array $user): string
    {
        return substr(hash('sha256', (string) $user['password']), 0, 16);
    }
}
