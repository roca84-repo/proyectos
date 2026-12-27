<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Request;
use App\Core\Response;
use App\Domain\Access\AccessService;

/** Utilidades de la Fase 3: control de acceso, asistencias y API. */
abstract class Phase3Case extends Phase2Case
{
    protected static array $p3 = [];

    /** Prepara una vez: plan general, plan por visitas, plan solo sucursal 1, segunda sucursal y socios. */
    protected function setup3(): array
    {
        if (self::$p3) {
            return self::$p3;
        }
        $a = $this->owner('a');
        $branch1 = Fixtures::$f['branchA'];
        $a->post('/app/branches', ['name' => 'Sucursal Dos A', 'status' => 'active']);
        $branch2 = (int) $this->db->value("SELECT id FROM branches WHERE organization_id = ? AND name = 'Sucursal Dos A'", [Fixtures::$f['orgA']]);
        $this->assertTrue($branch2 > 0, 'Segunda sucursal creada (' . json_encode($a->flash()) . ')');
        $general = $this->plan($a, 'Acceso General F3', 500);
        $visits = $this->plan($a, 'Diez Visitas F3', 300, ['duration_type' => 'visits', 'access_limit' => '2']);
        $local = $this->plan($a, 'Solo Matriz F3', 400, ['branch_ids' => [(string) $branch1]]);
        $today = today_local('America/Mexico_City');
        $mk = function (string $first, int $plan) use ($a, $today) {
            $id = $this->member($a, $first, 'Acceso');
            $a->post("/app/members/$id/memberships", ['membership_plan_id' => (string) $plan, 'starts_on' => $today]);
            $rec = $this->rec($id);
            $this->openCash($a);
            $this->pay($a, $id, (float) $rec['balance'], 'cash', [(int) $rec['id']]);
            return $id;
        };
        self::$p3 = [
            'branch1' => $branch1, 'branch2' => $branch2,
            'ok' => $mk('Valeria', $general), 'visits' => $mk('Mario', $visits), 'local' => $mk('Lucia', $local),
            'none' => $this->member($a, 'Sinplan', 'Acceso'),
        ];
        // Socio con saldo pendiente (amarillo): membresía vendida y no pagada.
        $debt = $this->member($a, 'Debora', 'Acceso');
        $a->post("/app/members/$debt/memberships", ['membership_plan_id' => (string) $general, 'starts_on' => $today]);
        self::$p3['debt'] = $debt;
        return self::$p3;
    }

    /** Genera la credencial del socio y regresa el secreto del enlace. */
    protected function credential(Client $c, int $member): string
    {
        $c->post("/app/members/$member/credential");
        $payload = json_decode((string) $this->db->value('SELECT payload FROM sessions WHERE id = ?', [$c->sessionId]), true);
        $link = (string) ($payload['_flash_new']['credential_link'] ?? '');
        $this->assertTrue(str_contains($link, '/portal/entrar?t='), 'Se muestra el enlace de la credencial una sola vez');
        parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
        return (string) $q['t'];
    }

    /** Activa el QR de acceso del portal (opción de Configuración) sin tocar los demás ajustes. */
    protected function enableQr(int $org, bool $on = true): void
    {
        $s = json_decode((string) $this->db->value('SELECT settings FROM organizations WHERE id = ?', [$org]), true) ?: [];
        $s['member_qr'] = $on;
        $this->db->update('organizations', ['settings' => json_encode($s)], ['id' => $org]);
    }

    /** El QR vigente que mostraría el teléfono del socio. */
    protected function qr(string $token): string
    {
        $this->enableQr(Fixtures::$f['orgA']);
        $this->enableQr(Fixtures::$f['orgB']);
        $r = $this->client('10.30.' . random_int(1, 250) . '.' . random_int(1, 250))->get('/credencial/code?t=' . $token);
        $this->assertStatus(200, $r, 'La credencial entrega un QR');
        return json_decode($r->body, true)['code'];
    }

    protected function scan(Client $c, string $code): array
    {
        $r = $c->post('/app/reception/scan', ['code' => $code]);
        $this->assertStatus(200, $r, 'Escaneo responde (' . $r->body . ')');
        return json_decode($r->body, true);
    }

    protected function useBranch(Client $c, int $branch): void
    {
        $c->post('/app/branch-switch', ['branch_id' => (string) $branch]);
    }

    protected function api(string $method, string $path, ?string $token, array $body = [], array $query = []): Response
    {
        $this->app->resetRequestState();
        $server = ['REMOTE_ADDR' => '10.40.' . random_int(1, 250) . '.' . random_int(1, 250), 'HTTP_USER_AGENT' => 'Torniquete', 'HTTP_HOST' => 'localhost'];
        if ($token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }
        return $this->app->handle(new Request($method, $path, $query, $body, $server));
    }

    protected function apiToken(Client $c, int $branch, array $abilities): string
    {
        $c->post('/app/settings/api', ['name' => 'Torniquete ' . random_int(1, 99999), 'branch_id' => (string) $branch, 'abilities' => $abilities]);
        $payload = json_decode((string) $this->db->value('SELECT payload FROM sessions WHERE id = ?', [$c->sessionId]), true);
        $tok = (string) ($payload['_flash_new']['new_token'] ?? '');
        $this->assertTrue(str_starts_with($tok, 'gc_'), 'Se muestra la llave nueva una sola vez (' . json_encode($c->flash()) . ')');
        return $tok;
    }
}

final class AccessTest extends Phase3Case
{
    public function testGreenQrRegistersAttendanceAndCannotBeReused(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $this->useBranch($a, $s['branch1']);
        $token = $this->credential($a, $s['ok']);
        $code = $this->qr($token);
        $this->assertTrue(str_starts_with($code, 'GC1.') && !str_contains($code, 'Valeria'), 'El QR está firmado y no contiene datos personales');
        $res = $this->scan($a, $code);
        $this->assertSame('green', $res['color'], 'Socio vigente y pagado → verde');
        $this->assertSame('granted', $res['result'], 'Acceso registrado');
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM access_events WHERE member_id = ? AND result = 'granted'", [$s['ok']]), 'Queda una asistencia');
        $again = $this->scan($a, $code);
        $this->assertSame('red', $again['color'], 'El mismo QR no se acepta dos veces');
        $this->assertTrue(str_contains(implode(' ', $again['reasons']), 'ya se utilizó'), 'Motivo: QR ya utilizado');
        // Un QR nuevo dentro del intervalo: entrada repetida, no cuenta como otra asistencia.
        $dup = $this->scan($a, $this->qr($token));
        $this->assertSame('duplicate', $dup['result'], 'Segunda entrada inmediata = entrada repetida');
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM access_events WHERE member_id = ? AND result IN ('granted','authorized')", [$s['ok']]), 'Sigue habiendo una asistencia');
    }

    public function testScenario6ExpiredQrIsRed(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $this->useBranch($a, $s['branch1']);
        $this->credential($a, $s['ok']);
        $link = $this->db->one('SELECT * FROM member_access_links WHERE member_id = ? AND revoked_at IS NULL', [$s['ok']]);
        $old = $this->app->make(AccessService::class)->issueQr($link, time() - 120)['code'];
        $res = $this->scan($a, $old);
        $this->assertSame('red', $res['color'], 'Escenario 6: QR vencido → rojo');
        $this->assertTrue(str_contains(implode(' ', $res['reasons']), 'vencido'), 'Motivo: QR vencido');
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM access_events WHERE result = 'denied' AND reasons LIKE '%vencido%'"), 'El intento rechazado queda registrado');
    }

    public function testScenario7UnauthorizedBranchIsRed(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $token = $this->credential($a, $s['local']);
        $this->useBranch($a, $s['branch2']);
        $res = $this->scan($a, $this->qr($token));
        $this->assertSame('red', $res['color'], 'Escenario 7: sucursal no incluida en el plan → rojo');
        $this->assertTrue(str_contains(implode(' ', $res['reasons']), 'no incluye esta sucursal'), 'Motivo: sucursal no autorizada');
        $this->useBranch($a, $s['branch1']);
        $this->assertSame('green', $this->scan($a, $this->qr($token))['color'], 'En su sucursal sí entra');
    }

    public function testTamperedForeignAndRevokedCodes(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $this->useBranch($a, $s['branch1']);
        $token = $this->credential($a, $s['debt']);
        $code = $this->qr($token);
        [$p, $data, $sig] = explode('.', $code);
        $bin = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4));
        $bin[7] = chr(ord($bin[7]) ^ 1); // otro enlace
        $forged = $p . '.' . rtrim(strtr(base64_encode($bin), '+/', '-_'), '=') . '.' . $sig;
        $this->assertSame('red', $this->scan($a, $forged)['color'], 'Un QR alterado se rechaza');
        $this->assertSame('red', $this->scan($a, 'texto cualquiera')['color'], 'Un texto cualquiera se rechaza');
        // Saldo pendiente → amarillo (revisión), sin descontar.
        $y = $this->scan($a, $code);
        $this->assertSame('yellow', $y['color'], 'Membresía con saldo pendiente → amarillo');
        // QR de la empresa A leído en la recepción de la empresa B.
        $b = $this->owner('b');
        $this->assertSame('red', $this->scan($b, $this->qr($token))['color'], 'El QR de otra empresa se rechaza');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM access_events WHERE organization_id = ? AND member_id IS NOT NULL', [Fixtures::$f['orgB']]),
            'La empresa B no ve al socio de A');
        // Revocar: el enlace y los QR emitidos dejan de servir.
        $fresh = $this->qr($token);
        $a->post("/app/members/{$s['debt']}/credential/revoke");
        $this->assertStatus(404, $this->client('10.30.9.9')->get('/credencial/code?t=' . $token), 'Credencial revocada no entrega QR');
        $this->assertSame('red', $this->scan($a, $fresh)['color'], 'Un QR emitido antes de revocar ya no sirve');
    }

    public function testVisitsAreConsumedOnlyOnce(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $this->useBranch($a, $s['branch1']);
        $this->db->update('organizations', ['settings' => json_encode(['duplicate_entry_minutes' => 0])], ['id' => Fixtures::$f['orgA']]);
        $token = $this->credential($a, $s['visits']);
        $mm = fn () => (int) $this->db->value("SELECT accesses_used FROM member_memberships WHERE member_id = ? AND status = 'active'", [$s['visits']]);
        $r1 = $this->scan($a, $this->qr($token));
        $this->assertSame(1, $mm(), 'Primera entrada descuenta una visita');
        $this->assertSame(1, $r1['member']['visits_left'], 'Muestra visitas restantes');
        $this->scan($a, $this->qr($token));
        $this->assertSame(2, $mm(), 'Segunda entrada descuenta otra');
        $r3 = $this->scan($a, $this->qr($token));
        $this->assertSame('red', $r3['color'], 'Sin visitas disponibles → rojo');
        $this->assertSame(2, $mm(), 'Un rechazo no descuenta');
        $this->db->update('organizations', ['settings' => json_encode(['duplicate_entry_minutes' => 10])], ['id' => Fixtures::$f['orgA']]);
    }

    public function testManualCheckinAndAuthorization(): void
    {
        $s = $this->setup3();
        $recep = $this->as('recep@a.test');
        $prev = $recep->get("/app/reception/members/{$s['none']}");
        $this->assertSame('red', json_decode($prev->body, true)['color'], 'Socio sin membresía → rojo en consulta');
        $this->assertStatus(403, $recep->post("/app/reception/members/{$s['none']}/authorize", ['reason' => 'Viene a pagar hoy']), 'Recepción no puede autorizar sin permiso');
        $before = (int) $this->db->value('SELECT COUNT(*) FROM access_events WHERE member_id = ?', [$s['none']]);
        $this->assertSame(0, $before, 'Consultar no registra nada');
        $a = $this->owner('a');
        $this->useBranch($a, $s['branch1']);
        $bad = $a->post("/app/reception/members/{$s['none']}/authorize", ['reason' => 'x']);
        $this->assertStatus(422, $bad, 'El motivo es obligatorio');
        $ok = json_decode($a->post("/app/reception/members/{$s['none']}/authorize", ['reason' => 'Pagará en la tarde'])->body, true);
        $this->assertSame('authorized', $ok['result'], 'Autorización manual registrada');
        $this->assertTrue((bool) $this->db->value("SELECT id FROM audit_logs WHERE action = 'access.manual_authorized' AND entity_id = ?", [(string) $s['none']]), 'La autorización queda en la bitácora');
        $chk = json_decode($recep->post("/app/reception/members/{$s['local']}/checkin")->body, true);
        $this->assertTrue(in_array($chk['result'], ['granted', 'duplicate'], true), 'Recepción registra entrada manual de un socio vigente');
    }

    public function testAccessEventsAreImmutable(): void
    {
        $this->setup3();
        $id = (int) $this->db->value('SELECT id FROM access_events ORDER BY id LIMIT 1');
        $this->assertThrows(fn () => $this->db->query("UPDATE access_events SET result = 'granted' WHERE id = ?", [$id]), \PDOException::class, 'No se puede modificar un registro de acceso');
        $this->assertThrows(fn () => $this->db->query('DELETE FROM access_events WHERE id = ?', [$id]), \PDOException::class, 'No se puede borrar un registro de acceso');
    }
}

final class ApiTest extends Phase3Case
{
    public function testApiAuthenticationAndAbilities(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $this->assertStatus(401, $this->api('POST', '/api/v1/access/validate', null, ['code' => 'x']), 'Sin llave → 401');
        $r = $this->api('POST', '/api/v1/access/validate', 'gc_' . str_repeat('0', 48), ['code' => 'x']);
        $this->assertStatus(401, $r, 'Llave inexistente → 401');
        $this->assertSame('no_autenticado', json_decode($r->body, true)['error'], 'Error en JSON');
        $this->assertTrue(!isset($r->headers['Set-Cookie']) && !isset($r->headers['X-Session-Id']), 'La API no crea sesión');
        $readOnly = $this->apiToken($a, $s['branch1'], ['members.read']);
        $this->assertStatus(403, $this->api('POST', '/api/v1/access/validate', $readOnly, ['code' => 'x']), 'Sin permiso access.validate → 403');
        $this->assertStatus(200, $this->api('GET', "/api/v1/members/{$s['ok']}/access", $readOnly), 'Consulta de socio con members.read');
        $this->assertTrue((bool) $this->db->value("SELECT id FROM api_tokens WHERE token_hash = ? AND last_used_at IS NOT NULL", [hash('sha256', $readOnly)]), 'Se registra el último uso');
        $this->assertTrue(!$this->db->value('SELECT id FROM api_tokens WHERE token_hash = ?', [$readOnly]), 'La llave no se guarda en claro');
    }

    public function testApiValidatesQrAndIsIsolated(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $dev = $this->apiToken($a, $s['branch1'], ['access.validate', 'attendance.read']);
        $this->useBranch($a, $s['branch1']);
        $this->db->update('organizations', ['settings' => json_encode(['duplicate_entry_minutes' => 0])], ['id' => Fixtures::$f['orgA']]);
        $token = $this->credential($a, $s['ok']);
        $r = $this->api('POST', '/api/v1/access/validate', $dev, ['code' => $this->qr($token)]);
        $body = json_decode($r->body, true);
        $this->assertStatus(200, $r, 'Validación por API');
        $this->assertTrue($body['open'] === true && $body['color'] === 'green', 'El torniquete abre para un socio vigente');
        $this->assertTrue(!isset($body['member']['balance']) && !isset($body['member']['phone']), 'La API no expone datos de más');
        $this->assertSame('api', $this->db->value('SELECT method FROM access_events ORDER BY id DESC LIMIT 1'), 'Registrado como acceso por dispositivo');
        $this->assertStatus(422, $this->api('POST', '/api/v1/access/validate', $dev, []), 'Falta el código → 422');
        $att = json_decode($this->api('GET', '/api/v1/attendances', $dev, [], ['from' => today_local('America/Mexico_City')])->body, true);
        $this->assertTrue($att['meta']['total'] >= 1 && isset($att['data'][0]['member']['name']), 'Lista de asistencias de la sucursal');
        // Llave de la empresa B: no ve ni valida socios de A.
        $bTok = $this->apiToken($this->owner('b'), Fixtures::$f['branchB'], ['access.validate', 'members.read']);
        $this->assertStatus(404, $this->api('GET', "/api/v1/members/{$s['ok']}/access", $bTok), 'Una llave no consulta socios de otra empresa');
        $this->assertSame('red', json_decode($this->api('POST', '/api/v1/access/validate', $bTok, ['code' => $this->qr($token)])->body, true)['color'], 'Ni valida sus QR');
        // Revocación inmediata.
        $id = (int) $this->db->value('SELECT id FROM api_tokens WHERE token_hash = ?', [hash('sha256', $dev)]);
        $a->post("/app/settings/api/$id/revoke");
        $this->assertStatus(401, $this->api('GET', '/api/v1/attendances', $dev), 'Llave revocada → 401');
        $this->assertStatus(403, $this->as('recep@a.test')->post("/app/settings/api/$id/revoke"), 'Recepción no administra llaves');
        $this->db->update('organizations', ['settings' => json_encode(['duplicate_entry_minutes' => 10])], ['id' => Fixtures::$f['orgA']]);
    }
}

final class Phase3PagesTest extends Phase3Case
{
    public function testPagesRenderAndExcel(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $this->useBranch($a, $s['branch1']);
        foreach (['/app/reception', '/app/attendance', '/app/attendance?result=all', "/app/members/{$s['ok']}?tab=acceso", '/app/settings/api', '/app',
            '/app/reports/view?r=attendance', '/app/reports/view?r=inactivity'] as $p) {
            $r = $a->get($p);
            $this->assertStatus(200, $r, "La página $p carga");
        }
        $token = $this->credential($a, $s['ok']);
        $this->enableQr(Fixtures::$f['orgA'], false);
        $this->assertTrue($this->client('10.31.0.9')->get('/credencial?t=' . $token)->status === 303, 'Sin QR de acceso, el enlace viejo lleva al portal');
        $this->assertStatus(404, $this->client('10.31.0.8')->get('/credencial/code?t=' . $token), 'Sin QR de acceso no se emiten códigos');
        $this->enableQr(Fixtures::$f['orgA']);
        $cred = $this->client('10.31.0.1')->get('/credencial?t=' . $token);
        $this->assertStatus(200, $cred, 'La credencial pública carga');
        $this->assertTrue(str_contains($cred->body, 'Valeria') && !str_contains($cred->body, 'Acceso</h1>'), 'Muestra solo el nombre de pila');
        $this->assertStatus(404, $this->client('10.31.0.2')->get('/credencial?t=' . str_repeat('a', 48)), 'Enlace inválido → no existe');
        $x = $a->get('/app/attendance/export?result=all');
        $this->assertTrue(str_contains($x->headers['Content-Type'] ?? '', 'spreadsheetml') && str_starts_with($x->body, 'PK'), 'Exportación de asistencias en Excel');
        $tmp = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($tmp, $x->body);
        $zip = new \ZipArchive();
        if (class_exists(\ZipArchive::class)) {
            $this->assertTrue($zip->open($tmp) === true && str_contains((string) $zip->getFromName('xl/worksheets/sheet1.xml'), 'Valeria'), 'El archivo Excel es válido y contiene los datos');
            $zip->close();
        }
        unlink($tmp);
        $this->assertStatus(403, $this->as('recep@a.test')->get('/app/attendance/export'), 'Recepción no exporta');
        $this->assertStatus(200, $this->client('10.31.0.3')->get('/api/docs'), 'Documentación de la API');
        $spec = $this->client('10.31.0.4')->get('/api/v1/openapi');
        $this->assertTrue(str_contains($spec->body, 'openapi: 3.0.3') && str_contains($spec->body, '/access/validate'), 'Especificación OpenAPI');
    }
}

final class KioskTest extends Phase3Case
{
    private function raw(string $method, string $path, array $query = [], array $body = [], array $server = []): Response
    {
        $this->app->resetRequestState();
        return $this->app->handle(new Request($method, $path, $query, $body, $server + ['REMOTE_ADDR' => '10.50.' . random_int(1, 250) . '.' . random_int(1, 250),
            'HTTP_USER_AGENT' => 'Tablet', 'HTTP_HOST' => 'localhost']));
    }

    private function kiosk(Client $a, int $branch, array $extra = []): string
    {
        $a->post('/app/settings/kiosks', $extra + ['branch_id' => (string) $branch, 'name' => 'Entrada ' . random_int(1, 99999), 'qr_seconds' => '30', 'allow_phone' => '1']);
        $row = $this->db->one('SELECT * FROM kiosks ORDER BY id DESC LIMIT 1');
        $this->assertTrue((bool) $row, 'Pantalla creada (' . json_encode($a->flash()) . ')');
        $this->assertTrue(!str_contains($row['token_enc'], '/registro') && strlen($row['token_hash']) === 64, 'El token se guarda cifrado y con hash');
        return $this->app->make(\App\Core\Crypto::class)->decrypt($row['token_enc']);
    }

    /** Código de la pantalla → parámetro c de la dirección del QR. */
    private function screenCode(string $tok): string
    {
        $r = $this->raw('GET', '/registro/code', ['k' => $tok]);
        $this->assertStatus(200, $r, 'La pantalla entrega su código');
        $d = json_decode($r->body, true);
        $this->assertTrue(str_contains($d['url'], '/entrada?c=GK1.') && $d['expires_in'] <= 30, 'El código es una dirección firmada que vence');
        parse_str((string) parse_url($d['url'], PHP_URL_QUERY), $q);
        return $q['c'];
    }

    private function pass(string $html): string
    {
        $this->assertTrue((bool) preg_match('/name="pass" value="([^"]+)"/', $html, $m), 'La página del celular incluye el pase');
        return html_entity_decode($m[1]);
    }

    public function testKioskScreenAndPhoneEntry(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $this->db->update('organizations', ['settings' => json_encode(['duplicate_entry_minutes' => 0])], ['id' => Fixtures::$f['orgA']]);
        $tok = $this->kiosk($a, $s['branch1'], ['title' => 'Bienvenido a Jaguar']);
        $screen = $this->raw('GET', '/registro', ['k' => $tok]);
        $this->assertStatus(200, $screen, 'La pantalla de registro carga sin iniciar sesión');
        $this->assertTrue(str_contains($screen->body, 'Bienvenido a Jaguar') && str_contains($screen->body, 'Escribe tu teléfono'), 'Muestra el título personalizado y el teclado');
        $this->assertTrue(!isset($screen->headers['X-Session-Id']), 'La pantalla no crea sesión');
        $this->assertStatus(404, $this->raw('GET', '/registro', ['k' => str_repeat('a', 48)]), 'Token falso → no existe');

        // Celular: escanea el código y escribe su teléfono.
        $phone = '55 1111 2222';
        $this->db->update('members', ['phone' => $phone], ['id' => $s['ok']]);
        $page = $this->raw('GET', '/entrada', ['c' => $this->screenCode($tok)]);
        $this->assertStatus(200, $page, 'El celular abre la página de entrada');
        $res = $this->raw('POST', '/entrada', [], ['pass' => $this->pass($page->body), 'phone' => '+52 ' . $phone]);
        $this->assertStatus(200, $res, 'Registro desde el celular');
        $this->assertTrue(str_contains($res->body, 'Entrada registrada') && str_contains($res->body, 'Valeria'), 'Confirma con el nombre de pila');
        $ev = $this->db->one('SELECT * FROM access_events ORDER BY id DESC LIMIT 1');
        $this->assertTrue($ev['method'] === 'self' && (int) $ev['member_id'] === $s['ok'] && $ev['result'] === 'granted' && $ev['kiosk_id'], 'Queda la asistencia con medio "celular"');
        $events = json_decode($this->raw('GET', '/registro/events', ['k' => $tok, 'after' => (string) ((int) $ev['id'] - 1)])->body, true);
        $this->assertSame('Valeria', $events['events'][0]['name'] ?? null, 'La pantalla muestra la bienvenida de quien escaneó');

        // Código viejo o alterado.
        $old = $this->app->make(\App\Domain\Access\KioskService::class);
        $k = $this->db->one('SELECT k.*, b.status AS branch_status, b.name AS branch_name FROM kiosks k JOIN branches b ON b.id = k.branch_id WHERE k.token_hash = ?', [hash('sha256', $tok)]);
        parse_str((string) parse_url($old->issue($k, time() - 300)['url'], PHP_URL_QUERY), $q);
        $this->assertStatus(410, $this->raw('GET', '/entrada', ['c' => $q['c']]), 'Un código viejo (foto del QR) ya no sirve');
        $this->assertStatus(410, $this->raw('GET', '/entrada', ['c' => substr($this->screenCode($tok), 0, -2) . 'xx']), 'Un código alterado no sirve');
        $this->assertStatus(410, $this->raw('POST', '/entrada', [], ['pass' => 'GK1.x.y', 'phone' => $phone]), 'Un pase falso no sirve');

        // Teléfono no registrado.
        $page = $this->raw('GET', '/entrada', ['c' => $this->screenCode($tok)]);
        $no = $this->raw('POST', '/entrada', [], ['pass' => $this->pass($page->body), 'phone' => '5500000001']);
        $this->assertStatus(422, $no, 'Teléfono desconocido');
        $this->assertTrue(str_contains($no->body, 'No encontramos ese teléfono'), 'Mensaje para acudir a recepción');
        $this->db->update('organizations', ['settings' => json_encode(['duplicate_entry_minutes' => 10])], ['id' => Fixtures::$f['orgA']]);
    }

    public function testDeviceRememberedAfterOpeningCredential(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $cred = $this->credential($a, $s['local']);
        $open = $this->raw('GET', '/portal/entrar', ['t' => $cred]);
        $this->assertSame($cred, $open->cookies['gc_cred'][0] ?? null, 'Abrir el enlace del portal recuerda el teléfono');
        $tok = $this->kiosk($a, $s['branch1']);
        $res = $this->raw('GET', '/entrada', ['c' => $this->screenCode($tok)], [], ['HTTP_COOKIE' => 'gc_cred=' . $cred]);
        $this->assertTrue(str_contains($res->body, 'Lucia') && (str_contains($res->body, 'Entrada registrada') || str_contains($res->body, 'ya estaba registrada')), 'Con la credencial abierta antes, escanear basta');
        // Una cookie de otra empresa no identifica.
        $tokB = $this->kiosk($this->owner('b'), Fixtures::$f['branchB']);
        $pageB = $this->raw('GET', '/entrada', ['c' => $this->screenCode($tokB)], [], ['HTTP_COOKIE' => 'gc_cred=' . $cred]);
        $this->assertTrue(!str_contains($pageB->body, 'Lucia'), 'La credencial de A no sirve en la pantalla de B');
    }

    public function testPhoneTypedOnceThenScanOnly(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $this->db->update('organizations', ['settings' => json_encode(['duplicate_entry_minutes' => 0])], ['id' => Fixtures::$f['orgA']]);
        $this->db->update('members', ['phone' => '81 2222 3333'], ['id' => $s['visits']]);
        $tok = $this->kiosk($a, $s['branch1']);
        $ua = ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Safari/604.1'];
        // Primera vez: escribe su teléfono y el teléfono queda asociado.
        $page = $this->raw('GET', '/entrada', ['c' => $this->screenCode($tok)], [], $ua);
        $this->assertTrue(str_contains($page->body, 'Solo se pide la primera vez'), 'Explica que el número se pide una sola vez');
        $first = $this->raw('POST', '/entrada', [], ['pass' => $this->pass($page->body), 'phone' => '8122223333'], $ua);
        $dev = $first->cookies['gc_dev'][0] ?? '';
        $this->assertTrue(strlen($dev) === 48 && str_contains($first->body, 'quedó asociado'), 'El teléfono queda asociado');
        $row = $this->db->one('SELECT * FROM member_devices WHERE member_id = ? AND revoked_at IS NULL', [$s['visits']]);
        $this->assertTrue($row && $row['token_hash'] === hash('sha256', $dev) && $row['label'] === 'iPhone Safari', 'Se guarda solo el hash y el tipo de teléfono');
        // Siguiente vez: solo escanea.
        $before = (int) $this->db->value('SELECT COUNT(*) FROM access_events WHERE member_id = ?', [$s['visits']]);
        $second = $this->raw('GET', '/entrada', ['c' => $this->screenCode($tok)], [], $ua + ['HTTP_COOKIE' => 'gc_dev=' . $dev]);
        $this->assertTrue(str_contains($second->body, 'Mario') && !str_contains($second->body, 'name="phone"'), 'Al escanear se registra sin escribir el número');
        $this->assertSame($before + 1, (int) $this->db->value('SELECT COUNT(*) FROM access_events WHERE member_id = ?', [$s['visits']]), 'Se registró el intento');
        // "No soy yo": desasocia.
        $forget = $this->raw('POST', '/entrada', [], ['pass' => $this->pass($second->body), 'mode' => 'forget'], ['HTTP_COOKIE' => 'gc_dev=' . $dev]);
        $this->assertTrue(str_contains($forget->body, 'ya no está asociado') && (int) ($forget->cookies['gc_dev'][1] ?? 0) < 0, 'Se puede desasociar el teléfono');
        $this->assertTrue((bool) $this->db->value('SELECT revoked_at FROM member_devices WHERE id = ?', [$row['id']]), 'Queda desvinculado');
        // Recepción ve y desvincula teléfonos.
        $this->raw('POST', '/entrada', [], ['pass' => $this->pass($forget->body), 'phone' => '8122223333'], $ua);
        $d2 = (int) $this->db->value('SELECT id FROM member_devices WHERE member_id = ? AND revoked_at IS NULL', [$s['visits']]);
        $this->assertTrue(str_contains($a->get("/app/members/{$s['visits']}?tab=acceso")->body, 'iPhone Safari'), 'El expediente muestra los teléfonos asociados');
        $a->post("/app/members/{$s['visits']}/devices/$d2/revoke");
        $this->assertTrue((bool) $this->db->value('SELECT revoked_at FROM member_devices WHERE id = ?', [$d2]), 'Recepción puede desvincular');
        $this->db->update('organizations', ['settings' => json_encode(['duplicate_entry_minutes' => 10])], ['id' => Fixtures::$f['orgA']]);
    }

    public function testSuperadminMfaIsConfigurable(): void
    {
        $u = $this->db->one('SELECT * FROM users WHERE is_superadmin = 1 LIMIT 1');
        $auth = $this->app->make(\App\Domain\Identity\Auth::class);
        $this->assertTrue(!$auth->mfaRequired($u), 'Por defecto no se exige a superadministradores');
        $this->db->query("INSERT INTO platform_settings (name, value, updated_at) VALUES ('superadmin_mfa', '1', NOW())");
        $this->assertTrue($auth->mfaRequired($u), 'Se puede exigir desde Ajustes');
        $this->db->query("DELETE FROM platform_settings WHERE name = 'superadmin_mfa'");
        $sa = $this->as('super@test.test');
        $this->assertStatus(200, $sa->get('/saas/settings'), 'Página de ajustes de la plataforma');
        $sa->post('/saas/settings', ['superadmin_mfa' => '1']);
        $this->assertSame('1', $this->db->value("SELECT value FROM platform_settings WHERE name = 'superadmin_mfa'"), 'Se guarda el ajuste');
        $sa->post('/saas/settings', []);
        $this->assertSame('0', $this->db->value("SELECT value FROM platform_settings WHERE name = 'superadmin_mfa'"), 'Se puede desactivar');
        $this->assertStatus(403, $this->owner('a')->get('/saas/settings'), 'Un gimnasio no entra a los ajustes de la plataforma');
    }

    public function testKeypadSharedPhoneAndPrivacy(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $tok = $this->kiosk($a, $s['branch1']);
        // Dos socios con el mismo teléfono (familia).
        $phone = '33 1234 9876';
        $this->db->update('members', ['phone' => $phone], ['id' => $s['debt']]);
        $this->db->update('members', ['whatsapp' => '523312349876'], ['id' => $s['none']]);
        $r = json_decode($this->raw('POST', '/registro/checkin', [], ['k' => $tok, 'phone' => '3312349876'])->body, true);
        $this->assertSame(2, count($r['choose'] ?? []), 'Teléfono compartido: pide elegir');
        $this->assertTrue(!str_contains(json_encode($r), 'Acceso'), 'Solo muestra nombre e inicial del apellido');
        $pick = json_decode($this->raw('POST', '/registro/checkin', [], ['k' => $tok, 'phone' => '3312349876', 'member_id' => (string) $s['debt']])->body, true);
        $this->assertSame('yellow', $pick['color'], 'Socio con saldo → amarillo');
        $this->assertTrue(!str_contains(json_encode($pick, JSON_UNESCAPED_UNICODE), '$') && !isset($pick['balance']), 'La pantalla no muestra adeudos');
        $this->assertSame('kiosk', $this->db->value('SELECT method FROM access_events ORDER BY id DESC LIMIT 1'), 'Registrado como pantalla (teléfono)');
        $bad = json_decode($this->raw('POST', '/registro/checkin', [], ['k' => $tok, 'phone' => '3312349876', 'member_id' => (string) $s['ok']])->body, true);
        $this->assertTrue(isset($bad['error']), 'No se puede elegir a un socio de otro teléfono');
        $this->assertSame(422, $this->raw('POST', '/registro/checkin', [], ['k' => $tok, 'phone' => '123'])->status, 'Teléfono incompleto → 422');
        // Desactivar la pantalla.
        $id = (int) $this->db->value('SELECT id FROM kiosks WHERE token_hash = ?', [hash('sha256', $tok)]);
        $this->assertStatus(403, $this->as('recep@a.test')->post("/app/settings/kiosks/$id/revoke"), 'Recepción no administra pantallas');
        $a->post("/app/settings/kiosks/$id/revoke");
        $this->assertStatus(404, $this->raw('GET', '/registro/code', ['k' => $tok]), 'Pantalla desactivada deja de entregar código');
    }

    public function testKioskAdminPages(): void
    {
        $s = $this->setup3();
        $a = $this->owner('a');
        $this->kiosk($a, $s['branch1']);
        $this->useBranch($a, $s['branch1']);
        $this->assertStatus(200, $a->get('/app/settings/kiosks'), 'Administración de pantallas');
        $open = $a->get('/app/reception/kiosk');
        $this->assertTrue($open->status === 302 && str_contains($open->headers['Location'] ?? '', '/registro?k='), 'Recepción abre la pantalla de su sucursal');
        $a->post('/app/settings/kiosks', ['branch_id' => (string) $s['branch1'], 'name' => 'Mala', 'qr_seconds' => '5']);
        $this->assertTrue(!$this->db->value("SELECT id FROM kiosks WHERE name = 'Mala'"), 'Rechaza un intervalo menor a 15 segundos');
    }
}
