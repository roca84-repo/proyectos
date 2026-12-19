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
        $res = new Response(\App\Core\View::render('public/credential', ['l' => $l, 'token' => (string) $r->input('t')]));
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
