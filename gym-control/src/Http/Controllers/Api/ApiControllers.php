<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Access\AccessService;
use App\Domain\Tenancy\TenantDb;
use App\Http\Controllers\Controller;

/**
 * API v1 para dispositivos de acceso. Autenticación con llave Bearer (middleware 'api').
 * La empresa y la sucursal vienen de la llave; el dispositivo no puede elegir otra.
 */
final class AccessApiController extends Controller
{
    private function token(Request $r): array
    {
        return $r->attributes['api_token'];
    }

    /** POST /api/v1/access/validate {"code": "GC1…"} */
    public function validateCode(Request $r): Response
    {
        $code = $r->body['code'] ?? null;
        if (!is_string($code) || trim($code) === '' || strlen($code) > 200) {
            return Response::json(['error' => 'datos_invalidos', 'fields' => ['code' => ['Envía el código leído del QR.']]], 422);
        }
        $tok = $this->token($r);
        $res = $this->service(AccessService::class)->scan($code, (int) $tok['branch_id'], 'api', (int) $tok['id']);
        return Response::json(self::publicResult($res));
    }

    /** GET /api/v1/members/{id}/access — consulta sin registrar entrada. */
    public function member(Request $r, int $id): Response
    {
        $t = $this->service(TenantDb::class);
        if (!$t->find('members', $id)) {
            throw new HttpException(404, 'Socio no encontrado.');
        }
        return Response::json(self::publicResult($this->service(AccessService::class)->preview($id, (int) $this->token($r)['branch_id'])));
    }

    /** GET /api/v1/attendances?from=YYYY-MM-DD&to=YYYY-MM-DD&page=1 */
    public function attendances(Request $r): Response
    {
        $tz = new \DateTimeZone(tenant()->organization()['timezone']);
        $from = (string) $r->input('from', today_local());
        $to = (string) $r->input('to', $from);
        foreach (['from' => $from, 'to' => $to] as $k => $v) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !strtotime($v)) {
                return Response::json(['error' => 'datos_invalidos', 'fields' => [$k => ['Usa el formato AAAA-MM-DD.']]], 422);
            }
        }
        if ((strtotime($to) - strtotime($from)) > 31 * 86400 || $to < $from) {
            return Response::json(['error' => 'datos_invalidos', 'fields' => ['to' => ['El rango debe ser de 0 a 31 días.']]], 422);
        }
        $page = max(1, (int) $r->input('page', 1));
        $p = ['a' => (new \DateTimeImmutable("$from 00:00:00", $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'b' => (new \DateTimeImmutable("$to 23:59:59", $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'br' => (int) $this->token($r)['branch_id']];
        $t = $this->service(TenantDb::class);
        $w = "e.organization_id = :org AND e.branch_id = :br AND e.result IN ('granted','authorized') AND e.created_at BETWEEN :a AND :b";
        $total = (int) $t->value("SELECT COUNT(*) FROM access_events e WHERE $w", $p);
        $rows = $t->all("SELECT e.id, e.created_at, e.result, e.method, e.member_id, m.member_number, m.first_name, m.last_name
            FROM access_events e JOIN members m ON m.id = e.member_id WHERE $w ORDER BY e.id LIMIT 100 OFFSET " . (($page - 1) * 100), $p);
        return Response::json([
            'data' => array_map(fn ($e) => ['id' => (int) $e['id'], 'at' => gmdate('c', strtotime($e['created_at'] . ' UTC')), 'result' => $e['result'],
                'method' => $e['method'], 'member' => ['id' => (int) $e['member_id'], 'number' => (int) $e['member_number'], 'name' => $e['first_name'] . ' ' . $e['last_name']]], $rows),
            'meta' => ['page' => $page, 'per_page' => 100, 'total' => $total],
        ]);
    }

    /** Lo que un dispositivo necesita: semáforo, motivos y datos mínimos del socio (sin teléfono ni correo). */
    private static function publicResult(array $res): array
    {
        $m = $res['member'];
        return ['result' => $res['result'], 'color' => $res['color'], 'open' => in_array($res['result'], ['granted', 'authorized', 'duplicate'], true),
            'label' => $res['label'], 'reasons' => $res['reasons'], 'recorded' => $res['recorded'],
            'member' => $m ? ['id' => $m['id'], 'number' => $m['number'], 'name' => $m['name'], 'plan' => $m['plan'], 'ends_on' => $m['ends_on'],
                'visits_left' => $m['visits_left']] : null];
    }
}

/** Credencial digital pública (sin sesión): el socio la abre en su celular. */
final class CredentialController extends Controller
{
    private function link(Request $r): array
    {
        $lim = app()->make(RateLimiter::class);
        $key = 'cred:' . $r->ip();
        if ($lim->tooManyAttempts($key, 40)) {
            throw new HttpException(429, 'Demasiadas solicitudes. Espera un minuto.');
        }
        $lim->hit($key, 60);
        $l = $this->service(AccessService::class)->linkByToken((string) $r->input('t', ''));
        if (!$l) {
            $lim->hit($key, 60); // los enlaces inválidos cuentan doble
            throw new HttpException(404, 'Esta credencial no existe o fue desactivada. Pide una nueva en recepción.');
        }
        return $l;
    }

    public function show(Request $r): Response
    {
        $l = $this->link($r);
        if (!AccessService::qrEnabled(db()->one('SELECT settings FROM organizations WHERE id = ?', [$l['organization_id']]) ?? [])) {
            // Sin QR de acceso: el enlace lleva al portal del socio.
            return new Response('', 303, ['Location' => url('/portal/entrar?t=' . rawurlencode((string) $r->input('t')))]);
        }
        $res = new Response(\App\Core\View::render('public/credential', ['l' => $l, 'token' => (string) $r->input('t')]));
        // Recuerda este teléfono: al escanear la pantalla de registro el socio queda identificado con un toque.
        $res->cookie('gc_cred', (string) $r->input('t'), 400 * 86400);
        $res->headers['Cache-Control'] = 'no-store';
        $res->headers['Referrer-Policy'] = 'no-referrer';
        $res->headers['X-Robots-Tag'] = 'noindex';
        return $res;
    }

    public function code(Request $r): Response
    {
        $l = $this->link($r);
        if ($l['org_status'] !== 'active') {
            return Response::json(['error' => 'El servicio del gimnasio no está activo.'], 403);
        }
        if (!AccessService::qrEnabled(db()->one('SELECT settings FROM organizations WHERE id = ?', [$l['organization_id']]) ?? [])) {
            return Response::json(['error' => 'Tu gimnasio no usa QR de acceso.'], 404);
        }
        app()->make(\App\Domain\Tenancy\TenantContext::class)->set(db()->one('SELECT * FROM organizations WHERE id = ?', [$l['organization_id']]), [], true, null);
        $res = Response::json($this->service(AccessService::class)->issueQr($l));
        $res->headers['Cache-Control'] = 'no-store';
        return $res;
    }
}

/** Documentación de la API (OpenAPI + Swagger UI). */
final class ApiDocsController extends Controller
{
    public function spec(Request $r): Response
    {
        $yaml = (string) file_get_contents(app()->basePath . '/docs/openapi.yaml');
        $yaml = str_replace('https://gym.example.com', rtrim(url('/'), '/'), $yaml);
        return new Response($yaml, 200, ['Content-Type' => 'application/yaml; charset=utf-8']);
    }

    public function ui(Request $r): Response
    {
        return new Response(\App\Core\View::render('public/api_docs'));
    }
}

/**
 * Pantalla pública de registro de entrada (kiosco) y la página que abre el socio al escanearla.
 * No usan sesión: la pantalla se identifica con su token secreto; el celular, con el pase firmado.
 */
final class KioskController extends Controller
{
    private function svc(): \App\Domain\Access\KioskService
    {
        return $this->service(\App\Domain\Access\KioskService::class);
    }

    private function throttle(string $key, int $max): void
    {
        $lim = app()->make(RateLimiter::class);
        if ($lim->tooManyAttempts($key, $max)) {
            throw new HttpException(429, 'Demasiados intentos. Espera un minuto.');
        }
        $lim->hit($key, 60);
    }

    private function kiosk(Request $r): array
    {
        $k = $this->svc()->boot((string) ($r->input('k') ?? $r->body['k'] ?? ''));
        if (!$k) {
            $this->throttle('kiosk-bad:' . $r->ip(), 20);
            throw new HttpException(404, 'Esta pantalla de registro no existe o fue desactivada.');
        }
        return $k;
    }

    private static function json(array $d, int $status = 200): Response
    {
        $res = Response::json($d, $status);
        $res->headers['Cache-Control'] = 'no-store';
        return $res;
    }

    public function show(Request $r): Response
    {
        $k = $this->kiosk($r);
        $this->svc()->touch($k);
        $res = new Response(\App\Core\View::render('public/kiosk', ['k' => $k, 'token' => (string) $r->input('k'),
            'last_id' => $this->svc()->eventsSince($k, PHP_INT_MAX)['last_id']]));
        $res->headers['Cache-Control'] = 'no-store';
        $res->headers['Referrer-Policy'] = 'no-referrer';
        $res->headers['X-Robots-Tag'] = 'noindex';
        return $res;
    }

    public function code(Request $r): Response
    {
        $k = $this->kiosk($r);
        $this->svc()->touch($k);
        return self::json($this->svc()->issue($k));
    }

    public function events(Request $r): Response
    {
        $k = $this->kiosk($r);
        return self::json($this->svc()->eventsSince($k, max(0, (int) $r->input('after', 0))));
    }

    /** Teléfono tecleado en la pantalla. */
    public function checkin(Request $r): Response
    {
        $k = $this->kiosk($r);
        if (!$k['allow_phone']) {
            return self::json(['error' => 'El registro con teléfono está desactivado en esta pantalla.'], 403);
        }
        try {
            $this->throttle('kiosk-phone:' . $k['id'], 40);
        } catch (HttpException) {
            return self::json(['error' => 'Demasiados intentos seguidos. Espera un momento.'], 429);
        }
        $phone = (string) ($r->body['phone'] ?? '');
        try {
            $res = $this->svc()->checkinByPhone($k, $phone, (int) ($r->body['member_id'] ?? 0) ?: null, 'kiosk');
            unset($res['member_id']);
        } catch (\DomainException $e) {
            return self::json(['error' => $e->getMessage()], 422);
        }
        return self::json($res);
    }

    /** Logotipo de la empresa y fondo de la pantalla (archivos privados). */
    public function media(Request $r): Response
    {
        $k = $this->kiosk($r);
        $rel = $r->input('f') === 'bg' ? $k['background_path'] : $k['org']['logo_path'];
        $file = $rel ? app()->basePath . '/storage/app/private/' . $rel : null;
        if (!$file || !is_file($file)) {
            throw new HttpException(404);
        }
        return new Response((string) file_get_contents($file), 200, [
            'Content-Type' => (new \finfo(FILEINFO_MIME_TYPE))->file($file), 'Cache-Control' => 'private, max-age=3600']);
    }

    // ---------- Celular del socio ----------

    public function entry(Request $r): Response
    {
        $this->throttle('entry:' . $r->ip(), 30);
        $open = $this->svc()->openFromPhone((string) $r->input('c', ''));
        if (!$open['ok']) {
            return $this->entryView(['error' => $open['error']], null, 410);
        }
        $k = $open['kiosk'];
        $member = $this->svc()->memberFromDevice($r->cookie('gc_cred'), (int) $k['organization_id'], $r->cookie('gc_dev'));
        if ($member) {
            // Teléfono ya asociado: escanear basta, la entrada se registra de inmediato.
            $res = $this->svc()->checkinMember($k, (int) $member['id'], 'self');
            return $this->entryView(['result' => $res, 'pass' => $open['pass'], 'linked' => true], $k);
        }
        return $this->entryView(['pass' => $open['pass'], 'allow_phone' => (bool) $k['allow_phone']], $k);
    }

    public function entryConfirm(Request $r): Response
    {
        $this->throttle('entry-post:' . $r->ip(), 12);
        $k = $this->svc()->fromPass((string) $r->input('pass', ''));
        if (!$k) {
            return $this->entryView(['error' => 'Pasó demasiado tiempo. Vuelve a escanear el código de la pantalla.'], null, 410);
        }
        $pass = (string) $r->input('pass');
        if ($r->input('mode') === 'forget') {
            $this->svc()->unlinkDevice($r->cookie('gc_dev'));
            $res = $this->entryView(['pass' => $pass, 'allow_phone' => (bool) $k['allow_phone'], 'forgotten' => true], $k);
            $res->cookie('gc_dev', '', -3600);
            $res->cookie('gc_cred', '', -3600);
            return $res;
        }
        if (!$k['allow_phone']) {
            return $this->entryView(['pass' => $pass, 'form_error' => 'Abre primero tu credencial digital en este teléfono.', 'allow_phone' => false], $k, 422);
        }
        try {
            $res = $this->svc()->checkinByPhone($k, (string) $r->input('phone', ''), (int) $r->input('member_id') ?: null, 'self');
        } catch (\DomainException $e) {
            $res = ['error' => $e->getMessage()];
        }
        if (isset($res['choose'])) {
            return $this->entryView(['pass' => $pass, 'choose' => $res['choose'], 'phone' => (string) $r->input('phone'), 'allow_phone' => true], $k);
        }
        if (isset($res['error'])) {
            return $this->entryView(['pass' => $pass, 'form_error' => $res['error'], 'allow_phone' => true], $k, 422);
        }
        // Primera vez: se asocia este teléfono al socio para que la próxima vez solo escanee.
        $view = $this->entryView(['result' => $res, 'pass' => $pass, 'just_linked' => true], $k);
        $view->cookie('gc_dev', $this->svc()->linkDevice((int) $k['organization_id'], (int) $res['member_id'], (string) ($r->server['HTTP_USER_AGENT'] ?? '')), 400 * 86400);
        return $view;
    }

    private function entryView(array $data, ?array $k, int $status = 200): Response
    {
        $res = new Response(\App\Core\View::render('public/entry', $data + ['k' => $k]), $status);
        $res->headers['Cache-Control'] = 'no-store';
        $res->headers['Referrer-Policy'] = 'no-referrer';
        $res->headers['X-Robots-Tag'] = 'noindex';
        return $res;
    }
}

/** Aviso de privacidad público de la plataforma (lo piden Meta y Mercado Pago). */
final class LegalController extends Controller
{
    public function privacy(Request $r): Response
    {
        return view('public/privacy', ['updated' => '27 de diciembre de 2026']);
    }
}
