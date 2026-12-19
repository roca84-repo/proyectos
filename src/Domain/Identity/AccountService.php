<?php
declare(strict_types=1);

namespace App\Domain\Identity;

use App\Core\Crypto;
use App\Core\Database;
use App\Core\Mailer;
use App\Core\Totp;

/** Contraseña, MFA, sesiones y recuperación de contraseña. */
final class AccountService
{
    public function __construct(private Database $db, private Crypto $crypto)
    {
    }

    public function changePassword(array $user, string $current, string $new): bool
    {
        if (!password_verify($current, $user['password'])) {
            return false;
        }
        $this->setPassword($user, $new, keepSessionId: session()->id());
        return true;
    }

    /** Cambia la contraseña y cierra todas las demás sesiones del usuario. */
    public function setPassword(array $user, string $new, ?string $keepSessionId = null): void
    {
        $hash = Auth::hashPassword($new);
        $this->db->update('users', ['password' => $hash, 'password_changed_at' => Database::now(), 'failed_login_count' => 0, 'locked_until' => null], ['id' => $user['id']]);
        $this->db->query('DELETE FROM sessions WHERE user_id = ? AND id <> ?', [$user['id'], (string) $keepSessionId]);
        if ($keepSessionId) {
            session()->put('auth.pwd', Auth::pwdFingerprint(['password' => $hash]));
        }
        app()->audit()->log('user.password_changed', 'user', $user['id'],
            organizationId: $user['organization_id'] ? (int) $user['organization_id'] : null);
    }

    // ---- MFA ----

    public function startMfaSetup(): string
    {
        $secret = Totp::generateSecret();
        session()->put('mfa.setup_secret', $secret);
        return $secret;
    }

    /** @return string[]|null códigos de recuperación en claro (se muestran una sola vez) */
    public function confirmMfa(array $user, string $code): ?array
    {
        $secret = session()->get('mfa.setup_secret');
        if (!$secret) {
            return null;
        }
        $step = Totp::verify($secret, $code);
        if ($step === null) {
            return null;
        }
        $codes = [];
        $hashes = [];
        for ($i = 0; $i < 8; $i++) {
            $c = strtoupper(bin2hex(random_bytes(3)));
            $c = substr($c, 0, 5) . '-' . substr(strtoupper(bin2hex(random_bytes(3))), 0, 5);
            $codes[] = $c;
            $hashes[] = password_hash($c, PASSWORD_BCRYPT, ['cost' => 10]);
        }
        $this->db->update('users', [
            'mfa_secret' => $this->crypto->encrypt($secret),
            'mfa_recovery_codes' => $this->crypto->encrypt(json_encode($hashes)),
            'mfa_enabled_at' => Database::now(),
            'mfa_last_step' => $step,
        ], ['id' => $user['id']]);
        session()->forget('mfa.setup_secret');
        app()->audit()->log('user.mfa_enabled', 'user', $user['id'],
            organizationId: $user['organization_id'] ? (int) $user['organization_id'] : null);
        return $codes;
    }

    public function disableMfa(array $user, ?array $actor = null): void
    {
        $this->db->update('users', ['mfa_secret' => null, 'mfa_recovery_codes' => null, 'mfa_enabled_at' => null, 'mfa_last_step' => null], ['id' => $user['id']]);
        app()->audit()->log($actor && $actor['id'] !== $user['id'] ? 'user.mfa_reset' : 'user.mfa_disabled', 'user', $user['id'],
            organizationId: $user['organization_id'] ? (int) $user['organization_id'] : null);
    }

    // ---- Sesiones ----

    public function sessions(int $userId): array
    {
        return $this->db->all('SELECT id, ip, user_agent, created_at, last_activity FROM sessions WHERE user_id = ? ORDER BY last_activity DESC', [$userId]);
    }

    public function revokeSession(int $userId, string $sessionId): bool
    {
        $n = $this->db->query('DELETE FROM sessions WHERE user_id = ? AND id = ?', [$userId, $sessionId])->rowCount();
        if ($n) {
            app()->audit()->log('user.session_revoked', 'user', $userId, null, ['session' => substr($sessionId, 0, 8)]);
        }
        return $n > 0;
    }

    public function revokeAll(int $userId, ?string $exceptId = null): int
    {
        $n = $this->db->query('DELETE FROM sessions WHERE user_id = ? AND id <> ?', [$userId, (string) $exceptId])->rowCount();
        app()->audit()->log('user.sessions_revoked', 'user', $userId, null, ['count' => $n]);
        return $n;
    }

    // ---- Recuperación de contraseña ----

    /** Siempre se comporta igual exista o no el correo (no revela cuentas). */
    public function sendResetLink(string $email): void
    {
        $user = $this->db->one("SELECT * FROM users WHERE email = ? AND status = 'active'", [mb_strtolower(trim($email))]);
        if (!$user) {
            return;
        }
        $minutes = (int) app()->config('security.password_reset_minutes');
        $link = $this->createResetLink($user, $minutes);
        app()->make(Mailer::class)->send(
            $user['email'],
            'Restablece tu contraseña de ' . app()->config('name'),
            "Hola {$user['name']}:\n\nPara crear una nueva contraseña entra a este enlace (vence en $minutes minutos):\n\n$link\n\nSi no lo solicitaste, ignora este correo."
        );
        app()->audit()->log('user.password_reset_requested', 'user', $user['id'],
            organizationId: $user['organization_id'] ? (int) $user['organization_id'] : null, userId: (int) $user['id']);
    }

    /** Genera un enlace de un solo uso para definir contraseña (reemplaza cualquier enlace anterior). */
    public function createResetLink(array $user, int $minutes): string
    {
        $token = bin2hex(random_bytes(32));
        $this->db->query(
            'REPLACE INTO password_reset_tokens (user_id, token_hash, expires_at, created_at) VALUES (?, ?, ?, ?)',
            [$user['id'], hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + $minutes * 60), Database::now()]
        );
        return url('/reset-password?email=' . rawurlencode($user['email']) . '&token=' . $token);
    }

    public function resetPassword(string $email, string $token, string $password): bool
    {
        $user = $this->db->one('SELECT * FROM users WHERE email = ?', [mb_strtolower(trim($email))]);
        if (!$user) {
            return false;
        }
        $row = $this->db->one('SELECT * FROM password_reset_tokens WHERE user_id = ?', [$user['id']]);
        if (!$row || strtotime($row['expires_at'] . ' UTC') < time() || !hash_equals($row['token_hash'], hash('sha256', $token))) {
            return false;
        }
        $this->db->query('DELETE FROM password_reset_tokens WHERE user_id = ?', [$user['id']]);
        $this->setPassword($user, $password);
        $this->db->query('DELETE FROM sessions WHERE user_id = ?', [$user['id']]);
        return true;
    }
}
