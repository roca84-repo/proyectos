<?php
declare(strict_types=1);

namespace Tests;

use App\Domain\Memberships\MembershipService;

/** Utilidades compartidas de la Fase 2. */
abstract class Phase2Case extends TestCase
{
    protected static array $s = [];

    protected function owner(string $org = 'a'): Client
    {
        $c = $this->client('10.20.0.' . ($org === 'a' ? 1 : 2));
        Fixtures::login($c, $this->app, "owner@$org.test");
        return $c;
    }

    protected function as(string $email): Client
    {
        $c = $this->client('10.21.' . random_int(1, 250) . '.' . random_int(1, 250));
        Fixtures::login($c, $this->app, $email);
        return $c;
    }

    protected function plan(Client $c, string $name, float $price, array $extra = []): int
    {
        $c->post('/app/membership-plans', $extra + ['name' => $name, 'price' => (string) $price, 'duration_type' => 'monthly', 'status' => 'active']);
        $id = (int) $this->db->value('SELECT id FROM membership_plans WHERE name = ?', [$name]);
        $this->assertTrue($id > 0, "Plan «{$name}» creado (" . json_encode($c->flash()) . ')');
        return $id;
    }

    protected function member(Client $c, string $first, string $last, array $extra = []): int
    {
        $branch = (int) $this->db->value('SELECT branch_id FROM sessions s JOIN users u ON u.id = s.user_id JOIN branch_user b ON b.user_id = u.id WHERE s.id = ? LIMIT 1', [$c->sessionId]);
        $c->post('/app/members', $extra + ['first_name' => $first, 'last_name' => $last, 'branch_id' => (string) $branch]);
        $id = (int) $this->db->value('SELECT id FROM members WHERE first_name = ? AND last_name = ? ORDER BY id DESC LIMIT 1', [$first, $last]);
        $this->assertTrue($id > 0, "Socio {$first} creado (" . json_encode($c->flash()) . ')');
        return $id;
    }

    protected function openCash(Client $c, float $amount = 500): void
    {
        $orgOfSession = (int) $this->db->value('SELECT u.organization_id FROM sessions s JOIN users u ON u.id = s.user_id WHERE s.id = ?', [$c->sessionId]);
        if ($this->db->value("SELECT id FROM cash_sessions WHERE organization_id = ? AND status = 'open'", [$orgOfSession])) {
            return;
        }
        $reg = (int) $this->db->value('SELECT id FROM cash_registers WHERE organization_id = ? ORDER BY id LIMIT 1', [$orgOfSession]);
        $c->post('/app/cash/open', ['cash_register_id' => (string) $reg, 'opening_amount' => (string) $amount]);
    }

    protected function methodId(int $org, string $kind): int
    {
        return (int) $this->db->value('SELECT id FROM payment_methods WHERE organization_id = ? AND kind = ? ORDER BY id LIMIT 1', [$org, $kind]);
    }

    protected function pay(Client $c, int $member, float $amount, string $kind = 'cash', array $recs = [], ?string $key = null, string $ref = ''): \App\Core\Response
    {
        $org = (int) $this->db->value('SELECT organization_id FROM members WHERE id = ?', [$member]);
        return $c->post('/app/payments', ['member_id' => (string) $member, 'amount' => (string) $amount, 'payment_method_id' => (string) $this->methodId($org, $kind),
            'receivable_ids' => array_map('strval', $recs), 'idempotency_key' => $key ?? bin2hex(random_bytes(16)), 'reference' => $ref]);
    }

    protected function rec(int $member): array
    {
        return $this->db->one('SELECT * FROM receivables WHERE member_id = ? ORDER BY id DESC LIMIT 1', [$member]);
    }
}

final class MembersTest extends Phase2Case
{
    public function testMemberNumbersAndDuplicates(): void
    {
        $a = $this->owner('a');
        $m1 = $this->member($a, 'Laura', 'Méndez', ['phone' => '9931110001', 'email' => 'laura@x.test']);
        $m2 = $this->member($a, 'Pedro', 'Ruiz', ['phone' => '9931110002']);
        $n1 = (int) $this->db->value('SELECT member_number FROM members WHERE id = ?', [$m1]);
        $this->assertSame($n1 + 1, (int) $this->db->value('SELECT member_number FROM members WHERE id = ?', [$m2]), 'Número de socio consecutivo');
        $before = (int) $this->db->value('SELECT COUNT(*) FROM members');
        $a->post('/app/members', ['first_name' => 'Laura', 'last_name' => 'Otra', 'phone' => '9931110001', 'branch_id' => (string) Fixtures::$f['branchA']]);
        $this->assertSame($before, (int) $this->db->value('SELECT COUNT(*) FROM members'), 'Duplicado por teléfono detenido');
        $this->assertSame('warning', $a->flash()['type'] ?? null, 'Se avisa del posible duplicado');
        $a->post('/app/members', ['first_name' => 'Laura', 'last_name' => 'Otra', 'phone' => '9931110001', 'branch_id' => (string) Fixtures::$f['branchA'], 'allow_duplicate' => '1']);
        $this->assertSame($before + 1, (int) $this->db->value('SELECT COUNT(*) FROM members'), 'Con confirmación sí se registra');
        $b = $this->owner('b');
        $mb = $this->member($b, 'Beto', 'Sur', ['phone' => '9931110001']);
        $this->assertSame(1, (int) $this->db->value('SELECT member_number FROM members WHERE id = ?', [$mb]), 'Cada empresa numera desde 1 y no ve duplicados ajenos');
        self::$s += ['laura' => $m1, 'pedro' => $m2, 'beto' => $mb];
    }

    public function testMembersAreIsolatedBetweenCompanies(): void
    {
        $b = $this->owner('b');
        $laura = self::$s['laura'];
        $this->assertStatus(404, $b->get("/app/members/$laura"), 'Expediente de otra empresa: 404');
        $this->assertStatus(404, $b->post("/app/members/$laura", ['first_name' => 'X', 'last_name' => 'Y', 'branch_id' => (string) Fixtures::$f['branchB']]), 'Edición ajena: 404');
        $this->assertTrue(!str_contains($b->get('/app/members?q=Laura')->body, 'Méndez'), 'La búsqueda no cruza empresas');
        $this->assertStatus(404, $b->get("/app/members/$laura/photo"), 'Foto ajena: 404');
    }

    public function testImportCsv(): void
    {
        $a = $this->owner('a');
        $csv = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($csv, "\xEF\xBB\xBFnombre,apellidos,telefono,correo,fecha_nacimiento\nRosa,Díaz,9932220001,rosa@x.test,01/02/1990\n,SinNombre,,,\nLaura,Duplicada,9931110001,,\nMario,Gómez,123,,\n");
        $a->post('/app/members/import', ['branch_id' => (string) Fixtures::$f['branchA']], ['file' => ['name' => 's.csv', 'type' => 'text/csv', 'tmp_name' => $csv, 'error' => 0, 'size' => filesize($csv)]]);
        $this->assertSame('1990-02-01', $this->db->value("SELECT birth_date FROM members WHERE first_name = 'Rosa'"), 'Fila válida importada con fecha convertida');
        $this->assertSame(null, $this->db->value("SELECT id FROM members WHERE last_name = 'Duplicada'"), 'Duplicado omitido');
        $this->assertSame(null, $this->db->value("SELECT id FROM members WHERE first_name = 'Mario'"), 'Teléfono inválido omitido');
        $page = $a->get('/app/members/import')->body;
        $this->assertTrue(str_contains($page, '1 importados') && str_contains($page, '3 omitidos'), 'Resumen de la importación');
    }
}

final class MembershipTest extends Phase2Case
{
    public function testSellCreatesChargeAndKeepsHistoricalPrice(): void
    {
        $a = $this->owner('a');
        $plan = $this->plan($a, 'Mensual A', 500, ['freeze_allowed' => '1', 'freeze_max_days' => '15', 'freeze_max_times' => '1']);
        self::$s['planA'] = $plan;
        $m = self::$s['laura'];
        $a->post("/app/members/$m/memberships", ['membership_plan_id' => (string) $plan, 'starts_on' => '2026-01-10']);
        $mm = $this->db->one('SELECT * FROM member_memberships WHERE member_id = ?', [$m]);
        $this->assertSame(['2026-01-10', '2026-02-09'], [$mm['starts_on'], $mm['ends_on']], 'Vigencia mensual calculada');
        $r = $this->rec($m);
        $this->assertSame(['500.00', 'pending'], [(string) $r['total'], $r['status']], 'Cargo pendiente por el precio del plan');
        $this->assertSame('initial', $this->db->value('SELECT type FROM membership_periods WHERE member_membership_id = ?', [$mm['id']]), 'Periodo inicial registrado');
        // Cambiar el precio del plan no altera lo vendido.
        $a->post("/app/membership-plans/$plan", ['name' => 'Mensual A', 'price' => '650', 'duration_type' => 'monthly', 'status' => 'active', 'freeze_allowed' => '1', 'freeze_max_days' => '15', 'freeze_max_times' => '1']);
        $this->assertSame('500.00', (string) $this->db->value('SELECT total FROM receivables WHERE id = ?', [$r['id']]), 'El cargo histórico conserva su precio');
        $this->assertSame('500.00', (string) (json_decode($this->db->value('SELECT plan_snapshot FROM member_memberships WHERE id = ?', [$mm['id']]), true)['price']), 'La membresía conserva sus condiciones');
        $this->assertThrows(fn () => $this->db->query('UPDATE membership_periods SET ends_on = ? WHERE member_membership_id = ?', ['2030-01-01', $mm['id']]), \PDOException::class, 'Las vigencias históricas no se modifican en la base');
        self::$s['mmLaura'] = (int) $mm['id'];
    }

    /** Escenario 10: pagos parciales y saldo pendiente. */
    public function testPartialPaymentsAndBalance(): void
    {
        $a = $this->owner('a');
        $this->openCash($a, 500);
        $m = self::$s['laura'];
        $r = $this->rec($m);
        $this->pay($a, $m, 200, 'cash', [$r['id']]);
        $r = $this->db->one('SELECT * FROM receivables WHERE id = ?', [$r['id']]);
        $this->assertSame(['partial', '200.00', '300.00'], [$r['status'], (string) $r['paid'], (string) $r['balance']], 'Pago parcial deja saldo');
        $access = $this->accessColor($m);
        $this->assertSame('yellow', $access, 'Con saldo pendiente el acceso requiere revisión');
        $this->assertThrows(fn () => $this->db->query("UPDATE receivables SET status = 'paid' WHERE id = ?", [$r['id']]), \PDOException::class, 'La base no permite marcar pagada una cuenta con saldo');
        $this->pay($a, $m, 350, 'transfer', [], null, 'SPEI-123');
        $r = $this->db->one('SELECT * FROM receivables WHERE id = ?', [$r['id']]);
        $this->assertSame(['paid', '0.00'], [$r['status'], (string) $r['balance']], 'Liquidada al cubrir el saldo');
        $credit = (float) $this->db->value("SELECT SUM(amount - applied_amount) FROM payments WHERE member_id = ? AND status = 'confirmed'", [$m]);
        $this->assertSame(50.0, $credit, 'El excedente queda como anticipo');
        $this->assertTrue(in_array($this->accessColor($m), ['green', 'red'], true), 'Pagado: ya no requiere revisión por saldo');
        $before = (int) $this->db->value('SELECT COUNT(*) FROM payments WHERE member_id = ?', [$m]);
        $this->pay($a, $m, 100, 'transfer');
        $this->assertSame($before, (int) $this->db->value('SELECT COUNT(*) FROM payments WHERE member_id = ?', [$m]), 'Transferencia sin referencia rechazada');
    }

    private function accessColor(int $memberId): string
    {
        $ctx = $this->app->make(\App\Domain\Tenancy\TenantContext::class);
        $ctx->set($this->db->one('SELECT * FROM organizations WHERE id = ?', [Fixtures::$f['orgA']]), [Fixtures::$f['branchA']], true, Fixtures::$f['branchA']);
        $ms = $this->app->make(MembershipService::class);
        $res = $ms->accessRight($memberId, Fixtures::$f['branchA'], new \DateTimeImmutable('2026-01-20 10:00', new \DateTimeZone('America/Mexico_City')));
        $this->app->resetRequestState();
        return $res['color'];
    }

    public function testDiscountRequiresPermission(): void
    {
        $recep = $this->as('recep@a.test');
        $m = self::$s['pedro'];
        $r = $recep->post("/app/members/$m/memberships", ['membership_plan_id' => (string) self::$s['planA'], 'starts_on' => today_local('America/Mexico_City'),
            'discount' => '100', 'discount_reason' => 'Amigo']);
        $this->assertStatus(403, $r, 'Recepcionista sin permiso no aplica descuentos');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM member_memberships WHERE member_id = ?', [$m]), 'No se vendió nada');
        $this->assertTrue((bool) $this->db->value("SELECT 1 FROM audit_logs WHERE action = 'discount.denied'"), 'Intento auditado');
        $a = $this->owner('a');
        $a->post("/app/members/$m/memberships", ['membership_plan_id' => (string) self::$s['planA'], 'starts_on' => today_local('America/Mexico_City'), 'discount' => '100', 'discount_reason' => 'Promoción']);
        $r = $this->rec($m);
        $this->assertSame(['650.00', '100.00', '550.00'], [(string) $r['amount'], (string) $r['discount'], (string) $r['total']], 'Descuento autorizado aplicado al precio vigente');
        $this->assertTrue((bool) $this->db->value("SELECT 1 FROM audit_logs WHERE action = 'receivable.created_with_discount'"), 'Descuento auditado');
    }

    public function testFreezeRenewAndChangePlan(): void
    {
        $a = $this->owner('a');
        $m = self::$s['pedro'];
        $mm = $this->db->one('SELECT * FROM member_memberships WHERE member_id = ?', [$m]);
        $a->post("/app/memberships/{$mm['id']}/freeze", ['days' => '30', 'reason' => 'Viaje']);
        $this->assertSame('active', $this->db->value('SELECT status FROM member_memberships WHERE id = ?', [$mm['id']]), 'Política: máximo 15 días');
        $a->post("/app/memberships/{$mm['id']}/freeze", ['days' => '10', 'reason' => 'Viaje']);
        $this->assertSame('frozen', $this->db->value('SELECT status FROM member_memberships WHERE id = ?', [$mm['id']]), 'Congelada');
        // Simula que pasaron 5 días congelada.
        $this->db->query('UPDATE membership_freezes SET starts_on = DATE_SUB(starts_on, INTERVAL 5 DAY) WHERE member_membership_id = ?', [$mm['id']]);
        $a->post("/app/memberships/{$mm['id']}/unfreeze");
        $after = $this->db->one('SELECT * FROM member_memberships WHERE id = ?', [$mm['id']]);
        $this->assertSame((new \DateTimeImmutable($mm['ends_on']))->modify('+5 days')->format('Y-m-d'), $after['ends_on'], 'La vigencia se extiende por los días congelados');
        $a->post("/app/memberships/{$mm['id']}/freeze", ['days' => '3', 'reason' => 'Otra vez']);
        $this->assertSame('active', $this->db->value('SELECT status FROM member_memberships WHERE id = ?', [$mm['id']]), 'Política: un congelamiento por membresía');
        // Renovación anticipada: inicia al día siguiente del vencimiento.
        $a->post("/app/memberships/{$mm['id']}/renew", []);
        $p = $this->db->one("SELECT * FROM membership_periods WHERE member_membership_id = ? ORDER BY id DESC LIMIT 1", [$mm['id']]);
        $this->assertSame(['early_renewal', (new \DateTimeImmutable($after['ends_on']))->modify('+1 day')->format('Y-m-d')], [$p['type'], $p['starts_on']], 'Renovación anticipada encadenada');
        // Cambio de plan conserva la anterior como histórica.
        $plan2 = $this->plan($a, 'Anual A', 5000, ['duration_type' => 'annual']);
        $a->post("/app/memberships/{$mm['id']}/change-plan", ['membership_plan_id' => (string) $plan2]);
        $this->assertSame('replaced', $this->db->value('SELECT status FROM member_memberships WHERE id = ?', [$mm['id']]), 'Membresía anterior sustituida');
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM member_memberships WHERE member_id = ? AND status = 'active'", [$m]), 'Una sola membresía activa');
    }

    public function testDailyMaintenanceExpiresMemberships(): void
    {
        $a = $this->owner('a');
        $m = $this->member($a, 'Vence', 'Pronto');
        $a->post("/app/members/$m/memberships", ['membership_plan_id' => (string) self::$s['planA'], 'starts_on' => '2025-01-01']);
        $this->app->make(MembershipService::class)->dailyMaintenance();
        $this->assertSame('expired', $this->db->value('SELECT status FROM member_memberships WHERE member_id = ?', [$m]), 'Membresía vencida por la tarea diaria');
        $this->assertSame('expired', $this->db->value('SELECT status FROM members WHERE id = ?', [$m]), 'Socio pasa a vencido');
    }

    public function testMemberLimitOfPlan(): void
    {
        $b = $this->owner('b');
        $this->db->query("INSERT INTO organization_feature_overrides (organization_id, feature_key, value, created_at) VALUES (?, 'max_members', '1', NOW())", [Fixtures::$f['orgB']]);
        $plan = $this->plan($b, 'Mensual B', 300);
        $b->post('/app/members/' . self::$s['beto'] . '/memberships', ['membership_plan_id' => (string) $plan, 'starts_on' => today_local('America/Mexico_City')]);
        $other = $this->member($b, 'Segundo', 'Socio');
        $b->post("/app/members/$other/memberships", ['membership_plan_id' => (string) $plan, 'starts_on' => today_local('America/Mexico_City')]);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM member_memberships WHERE member_id = ?', [$other]), 'Límite de socios activos del plan SaaS');
        $this->assertTrue(str_contains((string) ($b->flash()['message'] ?? ''), 'Tu plan permite 1'), 'Mensaje claro');
        $this->assertStatus(404, $b->post('/app/members/' . self::$s['beto'] . '/memberships', ['membership_plan_id' => (string) self::$s['planA'], 'starts_on' => today_local('America/Mexico_City')]), 'No se pueden vender planes de otra empresa');
        $this->db->query("DELETE FROM organization_feature_overrides WHERE organization_id = ? AND feature_key = 'max_members'", [Fixtures::$f['orgB']]);
    }
}

final class PaymentsTest extends Phase2Case
{
    /** Escenario 4: un pago se envía dos veces. */
    public function testSamePaymentSubmittedTwice(): void
    {
        $a = $this->owner('a');
        $this->openCash($a);
        $m = $this->member($a, 'Doble', 'Click');
        $a->post("/app/members/$m/memberships", ['membership_plan_id' => (string) self::$s['planA'], 'starts_on' => today_local('America/Mexico_City')]);
        $key = bin2hex(random_bytes(16));
        $r1 = $this->pay($a, $m, 650, 'cash', [], $key);
        $r2 = $this->pay($a, $m, 650, 'cash', [], $key);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM payments WHERE member_id = ?', [$m]), 'Un solo pago registrado');
        $this->assertSame($r1->headers['Location'], $r2->headers['Location'], 'El reenvío lleva al mismo pago');
        $this->assertSame('warning', $a->flash()['type'] ?? null, 'Se avisa que ya estaba registrado');
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM cash_movements cm JOIN payments p ON p.id = cm.payment_id WHERE p.member_id = ?", [$m]), 'Un solo movimiento de caja');
        self::$s['doble'] = $m;
    }

    /** Escenario 5: se cancela un pago ya confirmado. */
    public function testConfirmedPaymentOnlyReversedWithAuthorization(): void
    {
        $m = self::$s['doble'];
        $p = $this->db->one('SELECT * FROM payments WHERE member_id = ?', [$m]);
        $this->assertThrows(fn () => $this->db->query('DELETE FROM payments WHERE id = ?', [$p['id']]), \PDOException::class, 'La base impide borrar pagos');
        $this->assertThrows(fn () => $this->db->query('UPDATE payments SET amount = 1 WHERE id = ?', [$p['id']]), \PDOException::class, 'La base impide editar el importe');
        Fixtures::staff($this->app, Fixtures::$f['orgA'], Fixtures::$f['branchA'], 'cajero@a.test', 'cashier');
        $cashier = $this->as('cajero@a.test');
        $this->assertStatus(403, $cashier->post("/app/payments/{$p['id']}/reverse", ['reason' => 'Me equivoqué']), 'Cajero no puede reversar');
        $this->assertSame('confirmed', $this->db->value('SELECT status FROM payments WHERE id = ?', [$p['id']]), 'Sigue confirmado');
        $a = $this->owner('a');
        $a->post("/app/payments/{$p['id']}/reverse", ['reason' => 'Cobro duplicado en terminal']);
        $this->assertSame('reversed', $this->db->value('SELECT status FROM payments WHERE id = ?', [$p['id']]), 'Reversado, no borrado');
        $r = $this->rec($m);
        $this->assertSame(['pending', '650.00'], [$r['status'], (string) $r['balance']], 'La cuenta recupera su saldo');
        $this->assertSame(-650.0, (float) $this->db->value("SELECT amount FROM cash_movements WHERE payment_id = ? AND type = 'reversal'", [$p['id']]), 'Salida registrada en caja');
        $a->post("/app/payments/{$p['id']}/reverse", ['reason' => 'Otra vez']);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM payment_reversals WHERE payment_id = ?', [$p['id']]), 'No se reversa dos veces');
        $this->assertTrue((bool) $this->db->value("SELECT 1 FROM audit_logs WHERE action = 'payment.reversed'"), 'Reverso auditado');
    }

    /** Cobrar: elegir plan y fecha de inicio y cobrar en un solo paso. */
    public function testSellMembershipFromPaymentScreen(): void
    {
        $a = $this->owner('a');
        $this->openCash($a);
        $m = $this->member($a, 'Un', 'Paso');
        $plan = self::$s['planA'];
        $page = $a->get("/app/payments/create?member_id=$m")->body;
        $this->assertTrue(str_contains($page, 'Vender membresía') && str_contains($page, 'name="starts_on"'), 'Cobrar muestra plan y fecha de inicio');
        $key = bin2hex(random_bytes(16));
        $base = ['member_id' => (string) $m, 'amount' => '650', 'payment_method_id' => (string) $this->methodId(Fixtures::$f['orgA'], 'cash'),
            'idempotency_key' => $key, 'sell' => '1', 'membership_plan_id' => (string) $plan, 'starts_on' => '2027-01-31'];
        // Si el cobro falla (método inválido), la venta no queda a medias.
        $a->post('/app/payments', ['payment_method_id' => '999999'] + $base);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM member_memberships WHERE member_id = ?', [$m]), 'Sin pago no queda membresía vendida');
        $r1 = $a->post('/app/payments', $base);
        $mm = $this->db->one('SELECT * FROM member_memberships WHERE member_id = ?', [$m]);
        $this->assertSame([(int) $plan, '2027-01-31', MembershipService::endDate('2027-01-31', 'monthly', null)], [(int) $mm['membership_plan_id'], $mm['starts_on'], $mm['ends_on']], 'Membresía con el plan y la fecha elegidos');
        $r = $this->rec($m);
        $this->assertSame(['paid', '0.00'], [$r['status'], (string) $r['balance']], 'El cargo de la membresía quedó pagado');
        $this->assertSame('/app/payments/' . $this->db->value('SELECT id FROM payments WHERE member_id = ?', [$m]), parse_url($r1->headers['Location'], PHP_URL_PATH), 'Lleva al pago');
        $a->post('/app/payments', $base);
        $this->assertSame([1, 1], [(int) $this->db->value('SELECT COUNT(*) FROM member_memberships WHERE member_id = ?', [$m]),
            (int) $this->db->value('SELECT COUNT(*) FROM payments WHERE member_id = ?', [$m])], 'El doble envío no vende ni cobra dos veces');
        $next = $a->get("/app/payments/create?member_id=$m")->body;
        $this->assertTrue(str_contains($next, '2027-03-03'), 'La siguiente venta sugiere iniciar al día siguiente del vencimiento');
        // Descuento sin motivo: se pide.
        $a->post('/app/payments', ['idempotency_key' => bin2hex(random_bytes(16)), 'discount' => '50'] + $base);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM member_memberships WHERE member_id = ?', [$m]), 'Descuento sin motivo no se vende');
    }

    /** Avisos por WhatsApp sin costo: listas del día y liga wa.me. */
    public function testManualWhatsAppNotices(): void
    {
        $a = $this->owner('a');
        $today = today_local('America/Mexico_City');
        $soon = $this->member($a, 'Pronto', 'Vence', ['phone' => '9931260001']);
        $gone = $this->member($a, 'Ya', 'Vencio', ['phone' => '9931260002']);
        $nophone = $this->member($a, 'Sin', 'Cel');
        $a->post("/app/members/$soon/memberships", ['membership_plan_id' => (string) self::$s['planA'], 'starts_on' => (new \DateTimeImmutable($today))->modify('-1 month')->modify('+3 days')->format('Y-m-d')]);
        $a->post("/app/members/$gone/memberships", ['membership_plan_id' => (string) self::$s['planA'], 'starts_on' => (new \DateTimeImmutable($today))->modify('-1 month')->modify('-3 days')->format('Y-m-d')]);
        $a->post("/app/members/$nophone/memberships", ['membership_plan_id' => (string) self::$s['planA'], 'starts_on' => (new \DateTimeImmutable($today))->modify('-1 month')->modify('+2 days')->format('Y-m-d')]);
        $this->db->query("UPDATE member_memberships SET status = 'expired' WHERE member_id = ?", [$gone]);
        $page = $a->get('/app/notices');
        $this->assertTrue(str_contains($page->body, 'Pronto Vence') && !str_contains($page->body, 'Ya Vencio'), 'Por vencer lista a quien vence pronto');
        $this->assertTrue(str_contains($page->body, "/app/members/$nophone/edit"), 'Sin celular: pide agregarlo');
        $this->assertTrue(str_contains($page->headers['Content-Security-Policy'] ?? '', 'https://wa.me'), 'La página permite abrir WhatsApp');
        $this->assertTrue(str_contains($a->get('/app/notices?tipo=vencidos')->body, 'Ya Vencio'), 'Vencidos lista a quien ya venció');
        $res = $a->post('/app/notices/send', ['member_id' => (string) $soon, 'kind' => 'por_vencer']);
        $loc = $res->headers['Location'] ?? '';
        $this->assertTrue(str_starts_with($loc, 'https://wa.me/529931260001?text=') && str_contains(rawurldecode($loc), 'Hola Pronto'), 'Abre WhatsApp con el mensaje armado');
        $this->assertTrue(!str_contains(rawurldecode($loc), '/pagar/'), 'Sin Mercado Pago activo no lleva liga de pago');
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM member_notices WHERE member_id = ? AND kind = 'por_vencer'", [$soon]), 'Aviso registrado');
        $this->assertTrue(!str_contains($a->get('/app/notices')->body, 'Pronto Vence'), 'Ya avisado: se oculta de la lista');
        $this->assertTrue(str_contains($a->get('/app/notices?todos=1')->body, 'Pronto Vence'), 'Se puede mostrar a los ya avisados');
        $a->post('/app/notices/templates', ['por_vencer' => 'Hey {nombre}, vence {fecha}', 'vencidos' => '', 'cumple' => '']);
        $loc = $a->post('/app/notices/send', ['member_id' => (string) $soon, 'kind' => 'por_vencer'])->headers['Location'] ?? '';
        $this->assertTrue(str_contains(rawurldecode($loc), 'Hey Pronto, vence '), 'Usa el mensaje editado');
        $b = $this->owner('b');
        $this->assertStatus(404, $b->post('/app/notices/send', ['member_id' => (string) $soon, 'kind' => 'por_vencer']), 'No se avisa a socios de otra empresa');
    }

    public function testReceiptPdf(): void
    {
        $a = $this->owner('a');
        $pid = (int) $this->db->value('SELECT id FROM payments WHERE member_id = ? ORDER BY id LIMIT 1', [self::$s['laura']]);
        $r = $a->get("/app/payments/$pid/receipt");
        $this->assertTrue($r->status === 200 && str_starts_with($r->body, '%PDF-1.4') && str_contains($r->body, '%%EOF'), 'PDF válido');
        $this->assertTrue(str_contains($r->body, 'comprobante interno') && str_contains($r->body, 'CFDI'), 'Leyenda de que no es CFDI');
        $b = $this->owner('b');
        $this->assertStatus(404, $b->get("/app/payments/$pid/receipt"), 'Recibo de otra empresa: 404');
        $view = $a->get("/app/payments/$pid/recibo");
        $this->assertTrue($view->status === 200 && str_contains($view->body, 'RECIBO DE PAGO') && str_contains($view->body, 'Volver')
            && str_contains($view->body, "/app/payments/$pid/receipt"), 'El recibo se ve dentro de la app con botón para regresar y el PDF');
        $this->assertTrue(!str_contains($a->get("/app/payments/$pid")->body, 'target="_blank" rel="noopener"><svg'), 'El pago abre el recibo dentro de la app');
        $this->assertStatus(404, $b->get("/app/payments/$pid/recibo"), 'Recibo en la app de otra empresa: 404');
        $this->assertStatus(404, $b->post('/app/payments', ['member_id' => (string) self::$s['laura'], 'amount' => '10', 'payment_method_id' => (string) $this->methodId(Fixtures::$f['orgB'], 'cash'),
            'idempotency_key' => bin2hex(random_bytes(16))]), 'No se puede cobrar a socios de otra empresa');
    }
}

final class CashTest extends Phase2Case
{
    /** Escenario 8: un cajero intenta modificar un corte cerrado. */
    public function testClosedCashSessionIsImmutable(): void
    {
        $a = $this->owner('a');
        $s = $this->db->one("SELECT * FROM cash_sessions WHERE organization_id = ? AND status = 'open'", [Fixtures::$f['orgA']]);
        $a->post('/app/cash/movement', ['type' => 'withdrawal', 'amount' => '100', 'description' => 'Depósito a banco']);
        $a->post('/app/cash/movement', ['type' => 'withdrawal', 'amount' => '999999', 'description' => 'Excesivo']);
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM cash_movements WHERE cash_session_id = ? AND type = 'withdrawal'", [$s['id']]), 'No se retira más efectivo del que hay');
        $cashTotal = (float) $this->db->value("SELECT SUM(amount) FROM cash_movements WHERE cash_session_id = ? AND method_kind = 'cash'", [$s['id']]);
        $transfer = (float) $this->db->value("SELECT COALESCE(SUM(amount), 0) FROM cash_movements WHERE cash_session_id = ? AND method_kind = 'transfer'", [$s['id']]);
        $a->post("/app/cash/sessions/{$s['id']}/close", ['counted' => (string) ($cashTotal - 20), 'notes' => 'Faltan 20']);
        $closed = $this->db->one('SELECT * FROM cash_sessions WHERE id = ?', [$s['id']]);
        $this->assertSame(['closed', round($cashTotal, 2), -20.0], [$closed['status'], (float) $closed['expected_cash'], (float) $closed['difference']], 'Corte con esperado y diferencia');
        $this->assertSame(round($transfer, 2), (float) (json_decode($closed['totals'], true)['by_kind']['transfer']), 'Transferencias separadas del efectivo');
        $cashier = $this->as('cajero@a.test');
        $cashier->post("/app/cash/sessions/{$s['id']}/close", ['counted' => '999']);
        $this->assertSame((string) $closed['counted_cash'], (string) $this->db->value('SELECT counted_cash FROM cash_sessions WHERE id = ?', [$s['id']]), 'Un corte cerrado no se vuelve a cerrar');
        $this->assertThrows(fn () => $this->db->query('UPDATE cash_sessions SET counted_cash = 0 WHERE id = ?', [$s['id']]), \PDOException::class, 'La base impide modificar el corte cerrado');
        $this->assertThrows(fn () => $this->db->query("INSERT INTO cash_movements (organization_id, cash_session_id, type, method_kind, amount, description, created_by, created_at) VALUES (?, ?, 'income', 'cash', 5, 'x', ?, NOW())",
            [Fixtures::$f['orgA'], $s['id'], Fixtures::$f['ownerA']]), \PDOException::class, 'Ni agregarle movimientos');
        $before = (int) $this->db->value('SELECT COUNT(*) FROM payments');
        $this->pay($cashier, self::$s['laura'], 10);
        $this->assertSame($before, (int) $this->db->value('SELECT COUNT(*) FROM payments'), 'Sin caja abierta no se cobra');
        $this->assertTrue(str_contains((string) ($cashier->flash()['message'] ?? ''), 'No hay caja abierta'), 'Mensaje claro al cajero');
    }

    public function testExpensesFromCash(): void
    {
        $a = $this->owner('a');
        $this->openCash($a, 1000);
        $s = (int) $this->db->value("SELECT id FROM cash_sessions WHERE organization_id = ? AND status = 'open'", [Fixtures::$f['orgA']]);
        $cat = (int) $this->db->value("SELECT id FROM expense_categories WHERE organization_id = ? AND name = 'Limpieza'", [Fixtures::$f['orgA']]);
        $a->post('/app/expenses', ['expense_category_id' => (string) $cat, 'concept' => 'Cloro', 'amount' => '150', 'expense_date' => today_local('America/Mexico_City'), 'method_kind' => 'cash', 'from_cash' => '1']);
        $exp = (int) $this->db->value("SELECT id FROM expenses WHERE concept = 'Cloro'");
        $this->assertSame(850.0, (float) $this->db->value("SELECT SUM(amount) FROM cash_movements WHERE cash_session_id = ? AND method_kind = 'cash'", [$s]), 'El egreso sale de la caja');
        $a->post("/app/expenses/$exp/cancel", ['reason' => 'Error']);
        $this->assertSame(1000.0, (float) $this->db->value("SELECT SUM(amount) FROM cash_movements WHERE cash_session_id = ? AND method_kind = 'cash'", [$s]), 'Cancelarlo devuelve el efectivo con un movimiento nuevo');
        $this->assertSame('cancelled', $this->db->value('SELECT status FROM expenses WHERE id = ?', [$exp]), 'Egreso cancelado, no borrado');
    }
}

final class Phase2PagesTest extends Phase2Case
{
    public function testPagesAndReportsRender(): void
    {
        $a = $this->owner('a');
        $m = self::$s['laura'];
        $pid = (int) $this->db->value('SELECT id FROM payments WHERE member_id = ? LIMIT 1', [$m]);
        $sid = (int) $this->db->value('SELECT id FROM cash_sessions WHERE organization_id = ? LIMIT 1', [Fixtures::$f['orgA']]);
        $pages = ['/app', '/app?all=1', '/app/members', '/app/members?q=Laura', '/app/members?expiring=1&debt=1', '/app/members/create', "/app/members/$m/edit", '/app/members/import',
            '/app/membership-plans', '/app/membership-plans/create', '/app/membership-plans/' . self::$s['planA'] . '/edit', '/app/payments', '/app/payments/create',
            '/app/payments/create?q=Laura', "/app/payments/create?member_id=$m", "/app/payments/$pid", '/app/receivables', '/app/cash', "/app/cash/sessions/$sid",
            '/app/expenses', '/app/reports', '/app/settings/payment-methods', '/app/search?q=Laura'];
        foreach (['resumen', 'membresias', 'cuentas', 'notas', 'documentos', 'historial'] as $t) {
            $pages[] = "/app/members/$m?tab=$t";
        }
        foreach (array_keys(\App\Domain\Reports\ReportService::REPORTS) as $k) {
            $pages[] = "/app/reports/view?r=$k&from=2025-01-01&to=2026-12-31";
        }
        foreach ($pages as $p) {
            $r = $a->get($p);
            $this->assertStatus(200, $r, "GET $p");
            $this->assertTrue(!preg_match('/(Warning|Notice|Deprecated|Fatal error):/', $r->body), "Sin avisos de PHP en $p");
        }
        $csv = $a->get('/app/reports/export?r=income&from=2025-01-01&to=2026-12-31');
        $this->assertTrue(str_contains($csv->headers['Content-Type'] ?? '', 'spreadsheetml') && str_starts_with($csv->body, 'PK'), 'Exportación de reporte en Excel');
        $recep = $this->as('recep@a.test');
        $this->assertStatus(403, $recep->get('/app/reports'), 'Recepcionista sin reportes');
        $this->assertStatus(403, $recep->get('/app/expenses'), 'Recepcionista sin egresos');
        $this->assertStatus(200, $recep->get('/app/payments/create'), 'Recepcionista sí cobra');
    }

    public function testFinancialAuditChainStillValid(): void
    {
        $r = $this->app->make(\App\Domain\Audit\AuditLogger::class)->verify();
        $this->assertTrue($r['ok'], 'Bitácora íntegra tras todas las operaciones financieras');
    }
}
