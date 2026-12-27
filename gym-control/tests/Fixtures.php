<?php
declare(strict_types=1);

namespace Tests;

use App\Core\App;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Totp;
use App\Domain\Identity\Auth;
use App\Domain\Tenancy\OrganizationService;

/** Escenario base compartido: dos empresas (A en plan Profesional, B en Básico) y un superadministrador. */
final class Fixtures
{
    public const PASS = 'Clave12345678';
    public static array $f = [];

    public static function build(App $app): void
    {
        $db = $app->make(Database::class);
        $plan = fn (string $k) => (int) $db->value('SELECT id FROM saas_plans WHERE `key` = ?', [$k]);
        $db->update('saas_plans', ['price_monthly' => 999, 'price_yearly' => 9990], ['key' => 'profesional']);
        $db->update('saas_plans', ['price_monthly' => 499, 'price_yearly' => 4990], ['key' => 'basico']);
        $orgs = $app->make(OrganizationService::class);
        $a = $orgs->create(['name' => 'Empresa A'], ['name' => 'Dueño A', 'email' => 'owner@a.test', 'password' => self::PASS], $plan('profesional'), 'monthly', false);
        $b = $orgs->create(['name' => 'Empresa B'], ['name' => 'Dueño B', 'email' => 'owner@b.test', 'password' => self::PASS], $plan('basico'), 'monthly', false);
        $super = $db->insert('users', ['name' => 'Super', 'email' => 'super@test.test', 'password' => Auth::hashPassword(self::PASS),
            'is_superadmin' => 1, 'status' => 'active', 'created_at' => Database::now(), 'updated_at' => Database::now()]);
        self::$f = [
            'orgA' => $a['organization_id'], 'ownerA' => $a['owner_id'],
            'orgB' => $b['organization_id'], 'ownerB' => $b['owner_id'],
            'super' => $super,
            'branchA' => (int) $db->value('SELECT id FROM branches WHERE organization_id = ?', [$a['organization_id']]),
            'branchB' => (int) $db->value('SELECT id FROM branches WHERE organization_id = ?', [$b['organization_id']]),
        ];
        self::$f['recepA'] = self::staff($app, self::$f['orgA'], self::$f['branchA'], 'recep@a.test', 'receptionist');
        self::$f['instructorA'] = self::staff($app, self::$f['orgA'], self::$f['branchA'], 'instructor@a.test', 'instructor');
        self::$f['userB'] = self::staff($app, self::$f['orgB'], self::$f['branchB'], 'recep@b.test', 'receptionist');
        // MFA ya configurado para quienes lo requieren (propietarios, superadmin).
        foreach (['ownerA', 'ownerB', 'super'] as $k) {
            self::enableMfa($app, self::$f[$k]);
        }
    }

    public static function staff(App $app, int $org, int $branch, string $email, string $roleKey): int
    {
        $db = $app->make(Database::class);
        $id = $db->insert('users', ['organization_id' => $org, 'name' => "Usuario $email", 'email' => $email,
            'password' => Auth::hashPassword(self::PASS), 'status' => 'active', 'created_at' => Database::now(), 'updated_at' => Database::now()]);
        $role = (int) $db->value('SELECT id FROM roles WHERE organization_id = ? AND `key` = ?', [$org, $roleKey]);
        $db->insert('role_user', ['organization_id' => $org, 'role_id' => $role, 'user_id' => $id]);
        $db->insert('branch_user', ['organization_id' => $org, 'branch_id' => $branch, 'user_id' => $id]);
        return $id;
    }

    public static function secret(int $userId): string
    {
        return Totp::base32Encode(hash('sha1', 'secreto-prueba-' . $userId, true));
    }

    public static function enableMfa(App $app, int $userId): void
    {
        $crypto = $app->make(Crypto::class);
        $hashes = [password_hash('ABCDE-12345', PASSWORD_BCRYPT, ['cost' => 4])];
        $app->make(Database::class)->update('users', [
            'mfa_secret' => $crypto->encrypt(self::secret($userId)), 'mfa_recovery_codes' => $crypto->encrypt(json_encode($hashes)),
            'mfa_enabled_at' => Database::now(), 'mfa_last_step' => null,
        ], ['id' => $userId]);
    }

    /** Inicia sesión completa (contraseña + código TOTP si aplica). */
    public static function login(Client $c, App $app, string $email): void
    {
        $r = $c->login($email, self::PASS);
        if (str_ends_with((string) ($r->headers['Location'] ?? ''), '/mfa/challenge')) {
            $id = (int) $app->make(Database::class)->value('SELECT id FROM users WHERE email = ?', [$email]);
            // Las pruebas inician sesión muchas veces en el mismo periodo de 30 s; se libera el paso usado.
            $app->make(Database::class)->update('users', ['mfa_last_step' => null], ['id' => $id]);
            $c->post('/mfa/challenge', ['code' => Totp::code(self::secret($id), intdiv(time(), 30))]);
        }
    }
}
