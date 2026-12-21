<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Crypto;
use App\Core\Database;
use App\Core\Mailer;
use App\Core\Totp;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\Gate;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\TenantDb;

/** Pruebas unitarias de piezas de seguridad. */
final class UnitTest extends TestCase
{
    public function testTotpVectorRfc6238(): void
    {
        // RFC 6238, apéndice B: secreto ASCII "12345678901234567890", T = 59 s → 94287082 (6 dígitos: 287082)
        $secret = Totp::base32Encode('12345678901234567890');
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret, 'Base32 del secreto RFC');
        $this->assertSame('287082', Totp::code($secret, intdiv(59, 30)), 'Código TOTP RFC');
        $this->assertSame('12345678901234567890', Totp::base32Decode($secret), 'Base32 ida y vuelta');
    }

    public function testTotpRejectsReplay(): void
    {
        $s = Totp::generateSecret();
        $now = 1_700_000_000;
        $step = Totp::verify($s, Totp::code($s, intdiv($now, 30)), $now);
        $this->assertTrue($step !== null, 'Código válido aceptado');
        $this->assertSame(null, Totp::verify($s, Totp::code($s, intdiv($now, 30)), $now, $step), 'El mismo código no se acepta dos veces');
        $this->assertSame(null, Totp::verify($s, Totp::code($s, intdiv($now, 30) - 5), $now), 'Código viejo rechazado');
    }

    public function testCryptoRoundTripAndTamper(): void
    {
        $c = $this->app->make(Crypto::class);
        $enc = $c->encrypt('secreto');
        $this->assertSame('secreto', $c->decrypt($enc), 'Descifra');
        $raw = base64_decode($enc);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        $this->assertThrows(fn () => $c->decrypt(base64_encode($raw)), \RuntimeException::class, 'Dato alterado se rechaza');
    }

    public function testValidatorRules(): void
    {
        $v = new Validator($this->db);
        $ok = $v->validate(['rfc' => 'xaxx010101000', 'phone' => '(993) 123-4567', 'email' => 'A@B.MX'], ['rfc' => 'rfc', 'phone' => 'phone', 'email' => 'email']);
        $this->assertSame('XAXX010101000', $ok['rfc'], 'RFC normalizado');
        $this->assertSame('9931234567', $ok['phone'], 'Teléfono normalizado');
        $this->assertSame('a@b.mx', $ok['email'], 'Correo en minúsculas');
        $this->assertThrows(fn () => $v->validate(['rfc' => 'ABC'], ['rfc' => 'rfc']), ValidationException::class, 'RFC inválido');
        $this->assertThrows(fn () => $v->validate(['p' => 'corta1'], ['p' => 'password']), ValidationException::class, 'Contraseña débil');
    }

    public function testPermissionPatternExpansion(): void
    {
        $keys = ['a.view', 'a.create', 'b.view', 'roles.delete'];
        $this->assertSame(['a.view', 'a.create', 'b.view'], Gate::expand(['*', '!roles.delete'], $keys), 'Comodín con exclusión');
        $this->assertSame(['a.view', 'a.create'], Gate::expand(['a.*'], $keys), 'Comodín de módulo');
    }
}

/** Autenticación, MFA, sesiones y contraseñas. */
final class AuthTest extends TestCase
{
    public function testLoginFailsWithWrongPassword(): void
    {
        $c = $this->client('10.1.0.1');
        $r = $c->login('recep@a.test', 'incorrecta123');
        $this->assertRedirect('/login', $r, 'Regresa al login');
        $this->assertSame(null, $this->db->value('SELECT user_id FROM sessions WHERE id = ?', [$c->sessionId]), 'Sin usuario en sesión');
        $this->assertTrue((bool) $this->db->value("SELECT 1 FROM login_attempts WHERE email = 'recep@a.test' AND success = 0"), 'Intento fallido registrado');
    }

    public function testBruteForceThrottleAndLockout(): void
    {
        $email = 'lock@a.test';
        Fixtures::staff($this->app, Fixtures::$f['orgA'], Fixtures::$f['branchA'], $email, 'receptionist');
        $c = $this->client('10.2.0.1');
        for ($i = 0; $i < 5; $i++) {
            $c->login($email, 'mala-clave-' . $i);
        }
        $c->login($email, Fixtures::PASS);
        $this->assertSame(null, $this->db->value('SELECT user_id FROM sessions WHERE id = ?', [$c->sessionId]), 'Con 5 intentos por minuto se frena incluso la contraseña correcta');
        // Desde otras IP, más fallos → bloqueo de la cuenta.
        for ($i = 0; $i < 5; $i++) {
            $this->client('10.2.1.' . $i)->login($email, 'otra-mala-' . $i);
        }
        $this->assertTrue($this->db->value('SELECT locked_until FROM users WHERE email = ?', [$email]) !== null, 'Cuenta bloqueada tras 10 fallos');
        $c2 = $this->client('10.2.9.9');
        $c2->login($email, Fixtures::PASS);
        $this->assertSame(null, $this->db->value('SELECT user_id FROM sessions WHERE id = ?', [$c2->sessionId]), 'Bloqueada aun con contraseña correcta');
        $this->assertTrue((bool) $this->db->value("SELECT 1 FROM audit_logs WHERE action = 'auth.locked'"), 'Bloqueo auditado');
    }

    public function testSessionIdChangesOnLogin(): void
    {
        $c = $this->client();
        $c->get('/login');
        $before = $c->sessionId;
        $c->login('recep@a.test', Fixtures::PASS);
        $this->assertTrue($before !== $c->sessionId, 'Se regenera el id de sesión (anti fijación)');
        $this->assertSame(null, $this->db->value('SELECT id FROM sessions WHERE id = ?', [$before]), 'Sesión anterior eliminada');
    }

    public function testMfaChallengeRequiredAndRecoveryCode(): void
    {
        $c = $this->client('10.3.0.1');
        $r = $c->login('owner@a.test', Fixtures::PASS);
        $this->assertRedirect('/mfa/challenge', $r, 'Pide segundo factor');
        $this->assertRedirect('/login', $c->get('/app'), 'Sin segundo factor no hay acceso');
        $c->post('/mfa/challenge', ['code' => '000000']);
        $this->assertRedirect('/login', $c->get('/app'), 'Código incorrecto no da acceso');
        $r = $c->post('/mfa/challenge', ['code' => 'ABCDE-12345']);
        $this->assertRedirect('/app', $r, 'Código de recuperación válido');
        $this->assertStatus(200, $c->get('/app'), 'Dentro del panel');
        // El código de recuperación es de un solo uso.
        $c2 = $this->client('10.3.0.2');
        $c2->login('owner@a.test', Fixtures::PASS);
        $c2->post('/mfa/challenge', ['code' => 'ABCDE-12345']);
        $this->assertRedirect('/login', $c2->get('/app'), 'Código de recuperación no reutilizable');
        Fixtures::enableMfa($this->app, Fixtures::$f['ownerA']);
    }

    public function testRoleRequiringMfaForcesEnrollment(): void
    {
        $id = Fixtures::staff($this->app, Fixtures::$f['orgA'], Fixtures::$f['branchA'], 'gerente@a.test', 'manager');
        $c = $this->client();
        $c->login('gerente@a.test', Fixtures::PASS);
        $this->assertStatus(200, $c->get('/app/users'), 'Sin la opción activada, la verificación en dos pasos es voluntaria');
        $orgSettings = (string) $this->db->value('SELECT settings FROM organizations WHERE id = ?', [Fixtures::$f['orgA']]);
        $this->db->update('organizations', ['settings' => json_encode(['require_mfa' => true] + (json_decode($orgSettings, true) ?: []))], ['id' => Fixtures::$f['orgA']]);
        $this->assertRedirect('/account/mfa', $c->get('/app/users'), 'Con la opción activada, el gerente sin MFA es enviado a configurarlo');
        $this->assertStatus(200, $c->get('/account/mfa'), 'Pantalla de configuración disponible');
        $secret = json_decode((string) $this->db->value('SELECT payload FROM sessions WHERE id = ?', [$c->sessionId]), true)['mfa.setup_secret'];
        $c->post('/account/mfa/confirm', ['code' => Totp::code($secret, intdiv(time(), 30))]);
        $this->assertTrue($this->db->value('SELECT mfa_enabled_at FROM users WHERE id = ?', [$id]) !== null, 'MFA activado');
        $this->assertStatus(200, $c->get('/app/users'), 'Ya puede operar');
        $this->db->update('organizations', ['settings' => $orgSettings], ['id' => Fixtures::$f['orgA']]);
    }

    public function testCsrfRequired(): void
    {
        $c = $this->client();
        $r = $c->post('/login', ['email' => 'recep@a.test', 'password' => Fixtures::PASS, '_token' => 'falso']);
        $this->assertStatus(419, $r, 'POST sin token CSRF válido rechazado');
    }

    public function testPasswordChangeRevokesOtherSessions(): void
    {
        Fixtures::staff($this->app, Fixtures::$f['orgA'], Fixtures::$f['branchA'], 'pwd@a.test', 'receptionist');
        $phone = $this->client('10.4.0.1');
        $phone->login('pwd@a.test', Fixtures::PASS);
        $pc = $this->client('10.4.0.2');
        $pc->login('pwd@a.test', Fixtures::PASS);
        $pc->post('/account/password', ['current_password' => Fixtures::PASS, 'password' => 'NuevaClave2026', 'password_confirmation' => 'NuevaClave2026']);
        $this->assertStatus(200, $pc->get('/app'), 'La sesión que cambió la contraseña sigue activa');
        $this->assertRedirect('/login', $phone->get('/app'), 'La otra sesión fue cerrada');
        $this->assertRedirect('/login', $this->client('10.4.0.3')->login('pwd@a.test', Fixtures::PASS), 'La contraseña anterior ya no sirve');
    }

    public function testAdminSetsUserPasswordFromEdit(): void
    {
        $f = Fixtures::$f;
        $uid = Fixtures::staff($this->app, $f['orgA'], $f['branchA'], 'adminpwd@a.test', 'receptionist');
        $role = (int) $this->db->value("SELECT id FROM roles WHERE organization_id = ? AND `key` = 'receptionist'", [$f['orgA']]);
        $user = $this->client('10.4.1.1');
        $user->login('adminpwd@a.test', Fixtures::PASS);
        $owner = $this->client('10.4.1.2');
        Fixtures::login($owner, $this->app, 'owner@a.test');
        $base = ['name' => 'Usuario adminpwd', 'email' => 'adminpwd@a.test', 'role_ids' => [$role], 'branch_ids' => [$f['branchA']]];
        $this->assertTrue(str_contains($owner->get("/app/users/$uid/edit")->body, 'Nueva contraseña'), 'El formulario de edición muestra el campo');
        $owner->post("/app/users/$uid", $base + ['password' => 'corta', 'password_confirmation' => 'corta']);
        $this->assertStatus(200, $user->get('/app'), 'Contraseña inválida: no cambia nada');
        $owner->post("/app/users/$uid", $base + ['password' => '', 'password_confirmation' => '']);
        $this->assertStatus(200, $user->get('/app'), 'En blanco conserva la contraseña y las sesiones');
        $owner->post("/app/users/$uid", $base + ['password' => 'ClaveNueva2026', 'password_confirmation' => 'ClaveNueva2026']);
        $this->assertRedirect('/login', $user->get('/app'), 'Al cambiarla se cierran sus sesiones');
        $this->assertRedirect('/login', $this->client('10.4.1.3')->login('adminpwd@a.test', Fixtures::PASS), 'La anterior ya no sirve');
        $this->assertRedirect('/app', $this->client('10.4.1.4')->login('adminpwd@a.test', 'ClaveNueva2026'), 'Entra con la nueva');
        $this->assertTrue((bool) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE action = 'user.password_changed' AND entity_id = ?", [(string) $uid]), 'Queda en bitácora');
        // Un gerente no puede cambiar la contraseña del propietario.
        Fixtures::staff($this->app, $f['orgA'], $f['branchA'], 'gerpwd@a.test', 'manager');
        $mgr = $this->client('10.4.1.5');
        $mgr->login('gerpwd@a.test', Fixtures::PASS);
        $ownerRole = (int) $this->db->value("SELECT id FROM roles WHERE organization_id = ? AND `key` = 'owner'", [$f['orgA']]);
        $mgr->post("/app/users/{$f['ownerA']}", ['name' => 'Dueño A', 'email' => 'owner@a.test', 'role_ids' => [$ownerRole], 'branch_ids' => [$f['branchA']],
            'password' => 'Hackeada2026x', 'password_confirmation' => 'Hackeada2026x']);
        $this->assertRedirect('/login', $this->client('10.4.1.6')->login('owner@a.test', 'Hackeada2026x'), 'El gerente no pudo cambiar la del propietario');
    }

    public function testRevokeSessionFromAccount(): void
    {
        $a = $this->client('10.5.0.1');
        Fixtures::login($a, $this->app, 'owner@b.test');
        $b = $this->client('10.5.0.2');
        Fixtures::login($b, $this->app, 'owner@b.test');
        $a->post('/account/sessions/revoke', ['session' => $b->sessionId]);
        $this->assertRedirect('/login', $b->get('/app'), 'Dispositivo revocado pierde acceso');
        $this->assertStatus(200, $a->get('/app'), 'Dispositivo actual sigue');
    }

    public function testPasswordResetFlow(): void
    {
        Fixtures::staff($this->app, Fixtures::$f['orgA'], Fixtures::$f['branchA'], 'reset@a.test', 'receptionist');
        $mailer = $this->app->make(Mailer::class);
        $mailer->sent = [];
        $c = $this->client('10.6.0.1');
        $c->post('/forgot-password', ['email' => 'noexiste@a.test']);
        $this->assertSame(0, count($mailer->sent), 'No se envía nada a correos inexistentes');
        $this->assertSame('success', $c->flash()['type'] ?? null, 'Mismo mensaje exista o no el correo');
        $c->post('/forgot-password', ['email' => 'reset@a.test']);
        $this->assertSame(1, count($mailer->sent), 'Correo enviado');
        preg_match('/token=([a-f0-9]{64})/', $mailer->sent[0]['body'], $m);
        $r = $c->post('/reset-password', ['email' => 'reset@a.test', 'token' => str_repeat('a', 64), 'password' => 'Restablecida2026', 'password_confirmation' => 'Restablecida2026']);
        $this->assertRedirect('/forgot-password', $r, 'Token falso rechazado');
        $c->post('/reset-password', ['email' => 'reset@a.test', 'token' => $m[1], 'password' => 'Restablecida2026', 'password_confirmation' => 'Restablecida2026']);
        $r = $this->client('10.6.0.2')->login('reset@a.test', 'Restablecida2026');
        $this->assertRedirect('/app', $r, 'Entra con la nueva contraseña');
        $r = $c->post('/reset-password', ['email' => 'reset@a.test', 'token' => $m[1], 'password' => 'OtraClave20261', 'password_confirmation' => 'OtraClave20261']);
        $this->assertRedirect('/forgot-password', $r, 'El token es de un solo uso');
    }
}

/** Escenario 1 del prompt: aislamiento entre empresas. */
final class TenancyTest extends TestCase
{
    public function testCannotReadOtherCompanyRecords(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@a.test');
        $f = Fixtures::$f;
        $this->assertStatus(404, $c->get("/app/users/{$f['ownerB']}/edit"), 'Usuario de otra empresa: 404');
        $this->assertStatus(404, $c->get("/app/branches/{$f['branchB']}/edit"), 'Sucursal de otra empresa: 404');
        $roleB = (int) $this->db->value("SELECT id FROM roles WHERE organization_id = ? AND `key` = 'manager'", [$f['orgB']]);
        $this->assertStatus(404, $c->get("/app/roles/$roleB/edit"), 'Rol de otra empresa: 404');
        $list = $c->get('/app/users')->body;
        $this->assertTrue(!str_contains($list, 'owner@b.test') && str_contains($list, 'owner@a.test'), 'El listado solo muestra su empresa');
        $search = $c->get('/app/search?q=test')->body;
        $this->assertTrue(!str_contains($search, 'recep@b.test'), 'La búsqueda global no cruza empresas');
    }

    public function testCannotModifyOtherCompanyRecords(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@a.test');
        $f = Fixtures::$f;
        $r = $c->post("/app/branches/{$f['branchB']}", ['name' => 'Hackeada', 'status' => 'active']);
        $this->assertStatus(404, $r, 'Editar sucursal ajena: 404');
        $this->assertTrue($this->db->value('SELECT name FROM branches WHERE id = ?', [$f['branchB']]) !== 'Hackeada', 'La sucursal ajena no cambió');
        $this->assertStatus(404, $c->post("/app/users/{$f['userB']}/status", ['status' => 'disabled']), 'Desactivar usuario ajeno: 404');
        $this->assertSame('active', $this->db->value('SELECT status FROM users WHERE id = ?', [$f['userB']]), 'Usuario ajeno intacto');
    }

    public function testCannotAssignOtherCompanyBranchOrRole(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@a.test');
        $f = Fixtures::$f;
        $roleA = (int) $this->db->value("SELECT id FROM roles WHERE organization_id = ? AND `key` = 'cashier'", [$f['orgA']]);
        $roleB = (int) $this->db->value("SELECT id FROM roles WHERE organization_id = ? AND `key` = 'cashier'", [$f['orgB']]);
        $base = ['name' => 'Intruso', 'password' => 'Intruso123456', 'password_confirmation' => 'Intruso123456'];
        $c->post('/app/users', $base + ['email' => 'x1@a.test', 'role_ids' => [$roleA], 'branch_ids' => [$f['branchB']]]);
        $this->assertSame(null, $this->db->value("SELECT id FROM users WHERE email = 'x1@a.test'"), 'Sucursal de otra empresa rechazada');
        $c->post('/app/users', $base + ['email' => 'x2@a.test', 'role_ids' => [$roleB], 'branch_ids' => [$f['branchA']]]);
        $this->assertSame(null, $this->db->value("SELECT id FROM users WHERE email = 'x2@a.test'"), 'Rol de otra empresa rechazado');
        // Mandar organization_id en el formulario no cambia la empresa.
        $c->post('/app/users', $base + ['email' => 'x3@a.test', 'organization_id' => $f['orgB'], 'role_ids' => [$roleA], 'branch_ids' => [$f['branchA']]]);
        $this->assertSame($f['orgA'], (int) $this->db->value("SELECT organization_id FROM users WHERE email = 'x3@a.test'"), 'organization_id del navegador ignorado');
    }

    public function testDatabaseRejectsCrossTenantLinks(): void
    {
        $f = Fixtures::$f;
        $this->assertThrows(fn () => $this->db->insert('branch_user', ['organization_id' => $f['orgA'], 'branch_id' => $f['branchB'], 'user_id' => $f['ownerA']]),
            \PDOException::class, 'La FK compuesta impide ligar sucursal de B a usuario de A');
        $this->assertThrows(fn () => $this->db->insert('branch_user', ['organization_id' => $f['orgB'], 'branch_id' => $f['branchB'], 'user_id' => $f['ownerA']]),
            \PDOException::class, 'Ni declarando la empresa B con un usuario de A');
    }

    public function testTenantDbRefusesWithoutContextOrFilter(): void
    {
        $t = new TenantDb($this->db, new TenantContext());
        $this->assertThrows(fn () => $t->all('SELECT * FROM branches WHERE organization_id = :org'), \LogicException::class, 'Sin contexto no regresa datos');
        $ctx = new TenantContext();
        $ctx->set(['id' => Fixtures::$f['orgA']], [], false, null);
        $t = new TenantDb($this->db, $ctx);
        $this->assertThrows(fn () => $t->all('SELECT * FROM branches'), \LogicException::class, 'Consulta sin filtro :org rechazada');
        $this->assertThrows(fn () => $t->all('SELECT * FROM branches WHERE organization_id = :org', ['org' => Fixtures::$f['orgB']]), \LogicException::class, 'No se puede forzar otra empresa');
    }

    public function testSupportTicketsAreIsolated(): void
    {
        $b = $this->client();
        Fixtures::login($b, $this->app, 'owner@b.test');
        $b->post('/app/support', ['type' => 'ticket', 'subject' => 'Ayuda B', 'priority' => 'media', 'body' => 'Detalle']);
        $tid = (int) $this->db->value("SELECT id FROM support_tickets WHERE subject = 'Ayuda B'");
        $a = $this->client();
        Fixtures::login($a, $this->app, 'owner@a.test');
        $this->assertStatus(404, $a->get("/app/support/$tid"), 'Ticket de otra empresa: 404');
        // Nota interna del SaaS no visible para el gimnasio.
        $s = $this->client();
        Fixtures::login($s, $this->app, 'super@test.test');
        $s->post("/saas/tickets/$tid/reply", ['body' => 'NOTA-INTERNA-SECRETA', 'is_internal' => '1']);
        $s->post("/saas/tickets/$tid/reply", ['body' => 'Respuesta visible']);
        $page = $b->get("/app/support/$tid")->body;
        $this->assertTrue(str_contains($page, 'Respuesta visible') && !str_contains($page, 'NOTA-INTERNA-SECRETA'), 'Notas internas ocultas al cliente');
    }
}

/** Escenario 2 del prompt: permisos por rol. */
final class PermissionTest extends TestCase
{
    public function testReceptionistCannotUseAdminFunctions(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'recep@a.test');
        $this->assertStatus(200, $c->get('/app'), 'Recepcionista ve el dashboard');
        foreach (['/app/users', '/app/roles', '/app/settings', '/app/branches/create', '/app/audit', '/app/users/export'] as $path) {
            $this->assertStatus(403, $c->get($path), "Recepcionista sin acceso a $path");
        }
        $this->assertStatus(403, $c->post('/app/branches', ['name' => 'Nueva', 'status' => 'active']), 'No puede crear sucursales');
        $this->assertStatus(403, $c->get('/saas'), 'No entra al panel SaaS');
        $this->assertTrue((bool) $this->db->value("SELECT 1 FROM audit_logs WHERE action = 'auth.forbidden' AND user_id = ?", [Fixtures::$f['recepA']]), 'Intentos denegados auditados');
        $menu = $c->get('/app')->body;
        $this->assertTrue(!str_contains($menu, '/app/roles') && !str_contains($menu, '/app/settings'), 'El menú oculta lo que no puede usar');
    }

    public function testCannotEscalateOwnPrivileges(): void
    {
        $f = Fixtures::$f;
        $id = Fixtures::staff($this->app, $f['orgA'], $f['branchA'], 'admsuc@a.test', 'branch_admin');
        // Le damos users.* pero no roles.* ni el rol de propietario.
        $roleAdm = (int) $this->db->value("SELECT id FROM roles WHERE organization_id = ? AND `key` = 'branch_admin'", [$f['orgA']]);
        foreach (['users.view', 'users.create', 'users.update'] as $k) {
            $this->db->query('INSERT IGNORE INTO permission_role (role_id, permission_id) SELECT ?, id FROM permissions WHERE `key` = ?', [$roleAdm, $k]);
        }
        $c = $this->client();
        Fixtures::login($c, $this->app, 'admsuc@a.test');
        $owner = (int) $this->db->value('SELECT id FROM roles WHERE organization_id = ? AND is_locked = 1', [$f['orgA']]);
        $r = $c->post("/app/users/$id", ['name' => 'Yo', 'email' => 'admsuc@a.test', 'role_ids' => [$owner], 'branch_ids' => [$f['branchA']]]);
        $this->assertStatus(403, $r, 'No puede darse el rol de Propietario');
        $manager = (int) $this->db->value("SELECT id FROM roles WHERE organization_id = ? AND `key` = 'manager'", [$f['orgA']]);
        $this->assertStatus(403, $c->post("/app/users/$id", ['name' => 'Yo', 'email' => 'admsuc@a.test', 'role_ids' => [$manager], 'branch_ids' => [$f['branchA']]]),
            'No puede asignar un rol con permisos que no tiene');
        $this->assertSame([$roleAdm], array_map('intval', array_column($this->db->all('SELECT role_id FROM role_user WHERE user_id = ?', [$id]), 'role_id')), 'Sus roles no cambiaron');
    }

    public function testOwnerRoleAndLastOwnerProtected(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@a.test');
        $f = Fixtures::$f;
        $owner = (int) $this->db->value('SELECT id FROM roles WHERE organization_id = ? AND is_locked = 1', [$f['orgA']]);
        $c->post("/app/roles/$owner", ['name' => 'Cambiado', 'permissions' => []]);
        $this->assertSame('Propietario', $this->db->value('SELECT name FROM roles WHERE id = ?', [$owner]), 'Rol Propietario no editable');
        $cashier = (int) $this->db->value("SELECT id FROM roles WHERE organization_id = ? AND `key` = 'cashier'", [$f['orgA']]);
        $c->post("/app/users/{$f['ownerA']}", ['name' => 'Dueño A', 'email' => 'owner@a.test', 'role_ids' => [$cashier], 'branch_ids' => [$f['branchA']]]);
        $this->assertSame($owner, (int) $this->db->value('SELECT role_id FROM role_user WHERE user_id = ? AND role_id = ?', [$f['ownerA'], $owner]), 'No se quita el rol al único propietario');
        $c->post("/app/users/{$f['ownerA']}/status", ['status' => 'disabled']);
        $this->assertSame('active', $this->db->value('SELECT status FROM users WHERE id = ?', [$f['ownerA']]), 'No puede desactivarse a sí mismo');
    }

    public function testCustomRoleGrantsExactPermissions(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@a.test');
        $f = Fixtures::$f;
        $c->post('/app/roles', ['name' => 'Auditor externo', 'permissions' => ['audit.view', 'roles.delete', 'no.existe']]);
        $rid = (int) $this->db->value("SELECT id FROM roles WHERE organization_id = ? AND name = 'Auditor externo'", [$f['orgA']]);
        $keys = array_column($this->db->all('SELECT p.`key` FROM permission_role pr JOIN permissions p ON p.id = pr.permission_id WHERE pr.role_id = ? ORDER BY p.`key`', [$rid]), 'key');
        $this->assertSame(['audit.view', 'roles.delete'], $keys, 'Solo permisos válidos del catálogo');
        $uid = Fixtures::staff($this->app, $f['orgA'], $f['branchA'], 'auditor@a.test', 'judge');
        $this->db->query('DELETE FROM role_user WHERE user_id = ?', [$uid]);
        $this->db->insert('role_user', ['organization_id' => $f['orgA'], 'role_id' => $rid, 'user_id' => $uid]);
        $u = $this->client();
        Fixtures::login($u, $this->app, 'auditor@a.test');
        $this->assertStatus(200, $u->get('/app/audit'), 'Puede ver auditoría');
        $this->assertStatus(403, $u->get('/app/audit/export'), 'No puede exportar');
    }
}

/** Escenario 9 del prompt y gestión de sucursales/usuarios. */
final class PlanLimitTest extends TestCase
{
    public function testBranchLimitOfBasicPlan(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@b.test');
        $f = Fixtures::$f;
        $r = $c->post('/app/branches', ['name' => 'Segunda sucursal', 'status' => 'active']);
        $this->assertRedirect('/app/branches', $r, 'Regresa con error');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM branches WHERE organization_id = ?', [$f['orgB']]), 'Plan Básico: solo 1 sucursal');
        $this->assertTrue(str_contains($c->get('/app/branches')->body, 'Tu plan permite 1'), 'Mensaje claro al usuario');
        $this->assertTrue((bool) $this->db->value("SELECT 1 FROM audit_logs WHERE action = 'saas.limit_reached' AND organization_id = ?", [$f['orgB']]), 'Límite auditado');
        // Excepción desde el panel SaaS.
        $s = $this->client();
        Fixtures::login($s, $this->app, 'super@test.test');
        $s->post("/saas/organizations/{$f['orgB']}/override", ['feature_key' => 'max_branches', 'value' => '2', 'reason' => 'Promoción']);
        $c->post('/app/branches', ['name' => 'Segunda sucursal', 'status' => 'active', 'hours' => ['mon' => ['open' => '06:00', 'close' => '22:00']]]);
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM branches WHERE organization_id = ?', [$f['orgB']]), 'Con excepción ya puede');
        $hours = json_decode((string) $this->db->value("SELECT opening_hours FROM branches WHERE name = 'Segunda sucursal'"), true);
        $this->assertSame([['06:00', '22:00']], $hours['mon'] ?? null, 'Horario guardado');
    }

    public function testUserLimitOfBasicPlan(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@b.test');
        $f = Fixtures::$f;
        $role = (int) $this->db->value("SELECT id FROM roles WHERE organization_id = ? AND `key` = 'cashier'", [$f['orgB']]);
        $used = (int) $this->db->value("SELECT COUNT(*) FROM users WHERE organization_id = ? AND status = 'active'", [$f['orgB']]);
        for ($i = $used; $i < 5; $i++) {
            $c->post('/app/users', ['name' => "Cajero $i", 'email' => "caj$i@b.test", 'password' => 'Cajero123456', 'password_confirmation' => 'Cajero123456',
                'role_ids' => [$role], 'branch_ids' => [$f['branchB']]]);
        }
        $this->assertSame(3, (int) $this->db->value("SELECT COUNT(*) FROM users WHERE organization_id = ? AND status = 'active'", [$f['orgB']]), 'Plan Básico: máximo 3 usuarios activos');
    }

    /** Dos procesos crean al mismo tiempo la última sucursal permitida: solo uno debe lograrlo. */
    public function testConcurrentCreationRespectsLimit(): void
    {
        $f = Fixtures::$f;
        $orgId = (int) $this->db->value("SELECT id FROM organizations WHERE name = 'Empresa A'");
        $this->db->query("INSERT INTO organization_feature_overrides (organization_id, feature_key, value, created_at) VALUES (?, 'max_branches', ?, NOW())
            ON DUPLICATE KEY UPDATE value = VALUES(value)", [$orgId, (string) ((int) $this->db->value('SELECT COUNT(*) FROM branches WHERE organization_id = ? AND deleted_at IS NULL', [$orgId]) + 1)]);
        $cfg = $this->app->config('db');
        $procs = [];
        foreach (['Carrera 1', 'Carrera 2'] as $name) {
            $cmd = array_merge([PHP_BINARY, __DIR__ . '/concurrency_worker.php'], [$cfg['dsn'], $cfg['user'], (string) $cfg['pass'], (string) $orgId, $name]);
            $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$name]);
        }
        $out = [];
        foreach (['Carrera 1', 'Carrera 2'] as $i => $name) {
            $out[] = trim(stream_get_contents($pipes[$name][1]) . stream_get_contents($pipes[$name][2]));
            proc_close($procs[$i]);
        }
        sort($out);
        $this->assertSame(['limit', 'ok'], $out, 'Uno crea y el otro recibe el límite');
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM branches WHERE organization_id = ? AND name LIKE 'Carrera%'", [$orgId]), 'Sin sobrepasar el límite');
        $this->db->query("DELETE FROM organization_feature_overrides WHERE organization_id = ? AND feature_key = 'max_branches'", [$orgId]);
        $this->db->query("DELETE FROM branches WHERE organization_id = ? AND name LIKE 'Carrera%'", [$orgId]);
    }

    public function testCannotDeactivateLastActiveBranch(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@a.test');
        $c->post('/app/branches/' . Fixtures::$f['branchA'] . '/deactivate');
        $this->assertSame('active', $this->db->value('SELECT status FROM branches WHERE id = ?', [Fixtures::$f['branchA']]), 'Siempre queda una sucursal activa');
    }

    public function testValidationKeepsInputAndShowsErrors(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@a.test');
        $c->post('/app/branches', ['name' => 'Con CP malo', 'postal_code' => '12', 'status' => 'active']);
        $page = $c->get('/app/branches/create')->body;
        $this->assertTrue(str_contains($page, 'código postal debe tener 5 dígitos') && str_contains($page, 'Con CP malo'), 'Muestra error y conserva lo capturado');
    }
}

/** Panel SaaS y suscripciones. */
final class SaasTest extends TestCase
{
    public function testGymUsersCannotEnterSaasAndViceversa(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@a.test');
        $this->assertStatus(403, $c->get('/saas/organizations'), 'Propietario no entra al SaaS');
        $s = $this->client();
        Fixtures::login($s, $this->app, 'super@test.test');
        $this->assertRedirect('/saas', $s->get('/app'), 'Superadmin va a su panel');
    }

    public function testCreateOrganizationFromPanel(): void
    {
        $s = $this->client();
        Fixtures::login($s, $this->app, 'super@test.test');
        $plan = (int) $this->db->value("SELECT id FROM saas_plans WHERE `key` = 'empresarial'");
        $s->post('/saas/organizations', ['name' => 'Studio Nuevo', 'business_type' => 'studio', 'timezone' => 'America/Mexico_City', 'currency' => 'MXN',
            'rfc' => 'SNU200101AB1', 'owner_name' => 'Ana', 'owner_email' => 'ana@nuevo.test', 'owner_password' => 'AnaClave12345',
            'plan_id' => $plan, 'billing_cycle' => 'yearly', 'trial' => '1', 'branch_name' => 'Centro']);
        $org = $this->db->one("SELECT * FROM organizations WHERE name = 'Studio Nuevo'");
        $this->assertTrue($org !== null, 'Empresa creada');
        $this->assertSame(8, (int) $this->db->value('SELECT COUNT(*) FROM roles WHERE organization_id = ?', [$org['id']]), 'Roles plantilla copiados');
        $sub = $this->db->one('SELECT * FROM saas_subscriptions WHERE id = ?', [$org['current_subscription_id']]);
        $this->assertSame('trial', $sub['status'], 'Inicia en prueba');
        $this->assertSame('Centro', $this->db->value('SELECT name FROM branches WHERE organization_id = ?', [$org['id']]), 'Sucursal inicial');
        $c = $this->client();
        $c->login('ana@nuevo.test', 'AnaClave12345');
        $this->assertStatus(200, $c->get('/app'), 'La propietaria nueva entra sin verificación obligatoria (es configurable)');
    }

    public function testRenewalAndPlanChangeKeepHistory(): void
    {
        $f = Fixtures::$f;
        $subs = $this->app->make(SubscriptionService::class);
        $first = (int) $this->db->value('SELECT current_subscription_id FROM organizations WHERE id = ?', [$f['orgA']]);
        $orig = $this->db->one('SELECT * FROM saas_subscriptions WHERE id = ?', [$first]);
        $s = $this->client();
        Fixtures::login($s, $this->app, 'super@test.test');
        $s->post("/saas/subscriptions/$first/renew", ['billing_cycle' => 'monthly']);
        $second = (int) $this->db->value('SELECT current_subscription_id FROM organizations WHERE id = ?', [$f['orgA']]);
        $this->assertTrue($second !== $first, 'Renovación crea un nuevo periodo');
        $after = $this->db->one('SELECT * FROM saas_subscriptions WHERE id = ?', [$first]);
        $this->assertSame([$orig['starts_on'], $orig['ends_on'], 'replaced'], [$after['starts_on'], $after['ends_on'], $after['status']], 'El periodo anterior se conserva sin cambiar fechas');
        $new = $this->db->one('SELECT * FROM saas_subscriptions WHERE id = ?', [$second]);
        $this->assertSame((new \DateTimeImmutable($orig['ends_on']))->modify('+1 day')->format('Y-m-d'), $new['starts_on'], 'Inicia al día siguiente del vencimiento');
        // Cambio de precio del plan no altera suscripciones vigentes.
        $this->db->update('saas_plans', ['price_monthly' => 1500], ['key' => 'profesional']);
        $this->assertSame('999.00', (string) $this->db->value('SELECT price FROM saas_subscriptions WHERE id = ?', [$second]), 'Precio pactado congelado');
        $emp = (int) $this->db->value("SELECT id FROM saas_plans WHERE `key` = 'empresarial'");
        $subs->changePlan($second, $emp, 'yearly');
        $this->assertSame(['created', 'renewed', 'plan_changed'], array_column($this->db->all('SELECT type FROM saas_subscription_events WHERE organization_id = ? ORDER BY id', [$f['orgA']]), 'type'), 'Historial completo');
        $this->db->update('saas_plans', ['price_monthly' => 999], ['key' => 'profesional']);
    }

    public function testExpirationSuspendsAndRestrictsAccess(): void
    {
        $f = Fixtures::$f;
        $subs = $this->app->make(SubscriptionService::class);
        $sid = (int) $this->db->value('SELECT current_subscription_id FROM organizations WHERE id = ?', [$f['orgB']]);
        $ends = (string) $this->db->value('SELECT ends_on FROM saas_subscriptions WHERE id = ?', [$sid]);
        $day = fn (int $n) => (new \DateTimeImmutable($ends))->modify("+$n days")->format('Y-m-d');
        $subs->processExpirations($day(1));
        $this->assertSame('past_due', $this->db->value('SELECT status FROM saas_subscriptions WHERE id = ?', [$sid]), 'Al vencer pasa a tolerancia');
        $this->assertSame('active', $this->db->value('SELECT status FROM organizations WHERE id = ?', [$f['orgB']]), 'Durante la tolerancia sigue operando');
        $subs->processExpirations($day(9));
        $this->assertSame('expired', $this->db->value('SELECT status FROM saas_subscriptions WHERE id = ?', [$sid]), 'Tras la tolerancia expira');
        $this->assertSame('suspended', $this->db->value('SELECT status FROM organizations WHERE id = ?', [$f['orgB']]), 'Empresa suspendida');
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@b.test');
        $this->assertRedirect('/app/subscription', $c->get('/app/users'), 'Suspendida: solo suscripción y soporte');
        $this->assertStatus(200, $c->get('/app/subscription'), 'Puede ver su suscripción');
        // Renovar reactiva.
        $subs->renew($sid);
        $this->assertSame('active', $this->db->value('SELECT status FROM organizations WHERE id = ?', [$f['orgB']]), 'Renovar reactiva la empresa');
    }

    public function testCancelledCompanyCannotLogin(): void
    {
        $f = Fixtures::$f;
        $orgId = (int) $this->db->value("SELECT id FROM organizations WHERE name = 'Studio Nuevo'");
        $sid = (int) $this->db->value('SELECT current_subscription_id FROM organizations WHERE id = ?', [$orgId]);
        $this->app->make(SubscriptionService::class)->cancel($sid, 'Baja voluntaria');
        $c = $this->client('10.9.0.1');
        $this->assertRedirect('/login', $c->login('ana@nuevo.test', 'AnaClave12345'), 'Empresa cancelada no inicia sesión');
    }

    public function testPlanEditValidatesAndAudits(): void
    {
        $s = $this->client();
        Fixtures::login($s, $this->app, 'super@test.test');
        $id = (int) $this->db->value("SELECT id FROM saas_plans WHERE `key` = 'basico'");
        $payload = ['key' => 'basico', 'name' => 'Básico', 'price_monthly' => '549.50', 'price_yearly' => '5495', 'trial_days' => '7', 'sort_order' => '10',
            'is_active' => '1', 'is_public' => '1', 'features' => ['max_members' => '120', 'max_branches' => '1', 'max_users' => 'abc']];
        $s->post("/saas/plans/$id", $payload);
        $this->assertSame('499.00', (string) $this->db->value('SELECT price_monthly FROM saas_plans WHERE id = ?', [$id]), 'Límite inválido: no guarda nada');
        $payload['features']['max_users'] = '3';
        $s->post("/saas/plans/$id", $payload);
        $this->assertSame('549.50', (string) $this->db->value('SELECT price_monthly FROM saas_plans WHERE id = ?', [$id]), 'Plan actualizado');
        $this->assertSame('120', $this->db->value("SELECT value FROM saas_plan_features WHERE saas_plan_id = ? AND feature_key = 'max_members'", [$id]), 'Límite actualizado');
        $this->assertTrue((bool) $this->db->value("SELECT 1 FROM audit_logs WHERE action = 'saas.plan.updated'"), 'Cambio auditado');
    }
}

/** Bitácora de auditoría. */
final class AuditTest extends TestCase
{
    public function testChainIsValidAndImmutable(): void
    {
        $r = $this->app->make(AuditLogger::class)->verify();
        $this->assertTrue($r['ok'] && $r['checked'] > 20, "Cadena íntegra ({$r['checked']} registros)");
        $triggers = (int) $this->db->value("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_TABLE = 'audit_logs' AND TRIGGER_SCHEMA = DATABASE()");
        if ($triggers === 2) {
            $this->assertThrows(fn () => $this->db->query("UPDATE audit_logs SET action = 'x' WHERE id = 1"), \PDOException::class, 'UPDATE bloqueado por trigger');
            $this->assertThrows(fn () => $this->db->query('DELETE FROM audit_logs WHERE id = 1'), \PDOException::class, 'DELETE bloqueado por trigger');
        }
    }

    public function testTamperingIsDetected(): void
    {
        // Se simula una alteración en una copia de la tabla (la original es inmutable).
        $this->db->pdo()->exec('CREATE TEMPORARY TABLE audit_copy AS SELECT * FROM audit_logs');
        $this->db->pdo()->exec("UPDATE audit_copy SET new_values = JSON_OBJECT('price', '1') WHERE id = (SELECT MIN(id) + 3 FROM audit_logs)");
        $prev = AuditLogger::GENESIS;
        $broken = null;
        $ref = new \ReflectionMethod(AuditLogger::class, 'hash');
        foreach ($this->db->all('SELECT * FROM audit_copy ORDER BY id') as $r) {
            foreach (['old_values', 'new_values'] as $k) {
                $r[$k] = $r[$k] === null ? null : AuditLogger::canonicalJson(json_decode($r[$k], true));
            }
            if (!hash_equals($r['hash'], $ref->invoke(null, $prev, $r))) {
                $broken = (int) $r['id'];
                break;
            }
            $prev = $r['hash'];
        }
        $this->assertTrue($broken !== null, 'La alteración rompe la cadena y se detecta');
    }

    public function testSecretsNeverLogged(): void
    {
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM audit_logs WHERE new_values LIKE '%password%' OR new_values LIKE '%mfa_secret%' OR old_values LIKE '%$2y$%'"), 'Sin contraseñas ni secretos en la bitácora');
    }
}

/** Revisión de que todas las pantallas cargan con datos reales. */
final class PagesTest extends TestCase
{
    public function testGymPagesRender(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@a.test');
        $f = Fixtures::$f;
        foreach (['/app', '/app/branches', '/app/branches/create', "/app/branches/{$f['branchA']}/edit", '/app/users', '/app/users/create',
            "/app/users/{$f['recepA']}/edit", '/app/roles', '/app/roles/create', '/app/settings', '/app/subscription', '/app/audit',
            '/app/support', '/app/support/create', '/account', '/account/mfa', '/app/search?q=a'] as $p) {
            $r = $c->get($p);
            $this->assertStatus(200, $r, "GET $p");
            $this->assertTrue(!str_contains($r->body, 'Warning:') && !str_contains($r->body, 'Notice:') && !str_contains($r->body, 'Deprecated:'), "Sin avisos de PHP en $p");
        }
        $csv = $c->get('/app/users/export');
        $this->assertTrue(str_contains($csv->headers['Content-Type'] ?? '', 'spreadsheetml') && str_starts_with($csv->body, 'PK'), 'Exportación CSV');
    }

    public function testSaasPagesRender(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'super@test.test');
        $f = Fixtures::$f;
        $tid = (int) $this->db->value('SELECT id FROM support_tickets LIMIT 1');
        $plan = (int) $this->db->value('SELECT id FROM saas_plans LIMIT 1');
        foreach (['/saas', '/saas/organizations', '/saas/organizations/create', "/saas/organizations/{$f['orgA']}", "/saas/organizations/{$f['orgA']}/edit",
            '/saas/plans', '/saas/plans/create', "/saas/plans/$plan/edit", '/saas/subscriptions', '/saas/subscriptions?view=all', '/saas/tickets',
            "/saas/tickets/$tid", '/saas/audit', '/saas/organizations?q=Empresa'] as $p) {
            $r = $c->get($p);
            $this->assertStatus(200, $r, "GET $p");
            $this->assertTrue(!str_contains($r->body, 'Warning:') && !str_contains($r->body, 'Notice:'), "Sin avisos de PHP en $p");
        }
    }

    public function testLogoUploadValidatesRealType(): void
    {
        $c = $this->client();
        Fixtures::login($c, $this->app, 'owner@a.test');
        $fake = tempnam(sys_get_temp_dir(), 'gc');
        file_put_contents($fake, '<?php echo "no soy imagen";');
        $c->post('/app/settings/logo', [], ['logo' => ['name' => 'logo.png', 'type' => 'image/png', 'tmp_name' => $fake, 'error' => 0, 'size' => filesize($fake)]]);
        $this->assertSame(null, $this->db->value('SELECT logo_path FROM organizations WHERE id = ?', [Fixtures::$f['orgA']]), 'Archivo disfrazado de PNG rechazado');
        $png = tempnam(sys_get_temp_dir(), 'gc');
        file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $c->post('/app/settings/logo', [], ['logo' => ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => $png, 'error' => 0, 'size' => filesize($png)]]);
        $this->assertTrue((bool) $this->db->value('SELECT logo_path FROM organizations WHERE id = ?', [Fixtures::$f['orgA']]), 'PNG real aceptado');
        $this->assertStatus(200, $c->get('/app/settings/logo'), 'Se sirve a su empresa');
        $b = $this->client();
        Fixtures::login($b, $this->app, 'owner@b.test');
        $this->assertStatus(404, $b->get('/app/settings/logo'), 'Otra empresa no obtiene ese logotipo');
    }
}
