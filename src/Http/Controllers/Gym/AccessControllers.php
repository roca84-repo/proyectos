<?php
declare(strict_types=1);

namespace App\Http\Controllers\Gym;

use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Access\AccessService;
use App\Domain\Access\ApiTokenService;
use App\Domain\Members\MemberService;

/** Pantalla de recepción: escaneo de QR, búsqueda de socio y semáforo de acceso. */
final class ReceptionController extends GymController
{
    private function a(): AccessService
    {
        return $this->service(AccessService::class);
    }

    private function branch(): int
    {
        $b = tenant()->branchId();
        if (!$b) {
            throw new HttpException(422, 'Selecciona una sucursal para registrar accesos.');
        }
        return $b;
    }

    public function index(Request $r): Response
    {
        $b = tenant()->branchId();
        return view('gym/reception/index', [
            'branch' => $b ? $this->t()->find('branches', $b) : null,
            'recent' => $b ? $this->recent($b) : [],
        ]);
    }

    /** Últimos accesos de la sucursal (se refresca tras cada escaneo). */
    private function recent(int $branchId): array
    {
        return array_map(fn ($e) => [
            'time' => local_dt($e['created_at'], 'H:i'), 'name' => $e['member_id'] ? '#' . $e['member_number'] . ' ' . $e['first_name'] . ' ' . $e['last_name'] : 'Código no reconocido',
            'result' => $e['result'], 'label' => label('access_result', $e['result']), 'method' => label('access_method', $e['method']),
            'reasons' => (string) $e['reasons'], 'url' => $e['member_id'] ? url("/app/members/{$e['member_id']}") : null,
        ], $this->t()->all('SELECT e.*, m.member_number, m.first_name, m.last_name FROM access_events e LEFT JOIN members m ON m.id = e.member_id
            WHERE e.organization_id = :org AND e.branch_id = :b ORDER BY e.id DESC LIMIT 15', ['b' => $branchId]));
    }

    private function throttle(): void
    {
        $lim = app()->make(RateLimiter::class);
        $key = 'scan:' . auth()->id();
        if ($lim->tooManyAttempts($key, 60)) {
            throw new HttpException(429, 'Demasiados escaneos seguidos. Espera unos segundos.');
        }
        $lim->hit($key, 60);
    }

    public function scan(Request $r): Response
    {
        $this->throttle();
        $code = mb_substr(trim((string) $r->input('code', '')), 0, 200);
        if ($code === '') {
            return Response::json(['error' => 'Escanea o escribe el código.'], 422);
        }
        // Un número escrito a mano se trata como número de socio: muestra el semáforo sin registrar entrada.
        if (ctype_digit($code)) {
            $id = $this->t()->value('SELECT id FROM members WHERE organization_id = :org AND member_number = :n', ['n' => (int) $code]);
            if (!$id) {
                return Response::json(['error' => "No existe el socio número $code."], 404);
            }
            return Response::json($this->a()->preview((int) $id, $this->branch()) + ['recent' => $this->recent($this->branch())]);
        }
        $res = $this->a()->scan($code, $this->branch());
        return Response::json($res + ['recent' => $this->recent($this->branch())]);
    }

    public function search(Request $r): Response
    {
        $q = mb_substr(trim((string) $r->input('q', '')), 0, 80);
        if (mb_strlen($q) < 2 && !ctype_digit($q)) {
            return Response::json(['results' => []]);
        }
        $rows = $this->service(MemberService::class)->search(['q' => $q], 1, 10)['rows'];
        return Response::json(['results' => array_map(fn ($m) => [
            'id' => (int) $m['id'], 'title' => '#' . $m['member_number'] . ' ' . $m['first_name'] . ' ' . $m['last_name'],
            'subtitle' => trim(($m['phone'] ?? '') . ' · ' . label('member_status', $m['status']), ' ·'),
        ], $rows)]);
    }

    public function preview(Request $r, int $id): Response
    {
        return Response::json($this->a()->preview($id, $this->branch()));
    }

    public function checkin(Request $r, int $id): Response
    {
        $this->throttle();
        return Response::json($this->a()->checkin($id, $this->branch()) + ['recent' => $this->recent($this->branch())]);
    }

    public function authorize(Request $r, int $id): Response
    {
        $reason = trim((string) $r->input('reason', ''));
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
            return Response::json(['error' => 'Escribe el motivo de la autorización (de 5 a 200 caracteres).'], 422);
        }
        try {
            $res = $this->a()->authorize($id, $this->branch(), $reason);
        } catch (\DomainException $e) {
            return Response::json(['error' => $e->getMessage()], 409);
        }
        return Response::json($res + ['recent' => $this->recent($this->branch())]);
    }
}

/** Historial de asistencias y accesos. */
final class AttendanceController extends GymController
{
    private function query(Request $r, ?int $limit, int $offset = 0): array
    {
        $f = [
            'from' => $this->date($r->input('from')) ?? (new \DateTimeImmutable(today_local()))->modify('-6 days')->format('Y-m-d'),
            'to' => $this->date($r->input('to')) ?? today_local(),
            'branch_id' => (int) $r->input('branch_id') ?: null,
            'result' => in_array($r->input('result'), ['entries', 'rejected', 'all'], true) ? $r->input('result') : 'entries',
            'q' => mb_substr(trim((string) $r->input('q', '')), 0, 80),
            'member_id' => (int) $r->input('member_id') ?: null,
        ];
        $tz = new \DateTimeZone(tenant()->organization()['timezone']);
        $p = [
            'a' => (new \DateTimeImmutable($f['from'] . ' 00:00:00', $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'b' => (new \DateTimeImmutable($f['to'] . ' 23:59:59', $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];
        $w = 'e.organization_id = :org AND e.created_at BETWEEN :a AND :b';
        if ($f['branch_id']) {
            tenant()->assertBranch($f['branch_id']);
            $w .= ' AND e.branch_id = :br';
            $p['br'] = $f['branch_id'];
        } elseif (!tenant()->hasAllBranches()) {
            $w .= ' AND e.branch_id IN (' . (implode(',', tenant()->allowedBranchIds()) ?: '0') . ')';
        }
        $w .= match ($f['result']) {
            'entries' => " AND e.result IN ('granted','authorized')",
            'rejected' => " AND e.result IN ('denied','review')",
            default => '',
        };
        if ($f['member_id']) {
            $w .= ' AND e.member_id = :mid';
            $p['mid'] = $f['member_id'];
        }
        if ($f['q'] !== '') {
            $w .= " AND (CONCAT(m.first_name, ' ', m.last_name) LIKE :q OR m.member_number = :qn)";
            $p['q'] = '%' . $f['q'] . '%';
            $p['qn'] = ctype_digit($f['q']) ? (int) $f['q'] : -1;
        }
        $from = "FROM access_events e JOIN branches b ON b.id = e.branch_id LEFT JOIN members m ON m.id = e.member_id
            LEFT JOIN users u ON u.id = e.user_id LEFT JOIN api_tokens t ON t.id = e.api_token_id WHERE $w";
        $total = (int) $this->t()->value("SELECT COUNT(*) $from", $p);
        $rows = $this->t()->all("SELECT e.*, b.name AS branch_name, m.member_number, m.first_name, m.last_name, u.name AS user_name, t.name AS device
            $from ORDER BY e.id DESC" . ($limit ? " LIMIT $limit OFFSET $offset" : ' LIMIT 20000'), $p);
        return [$f, $rows, $total];
    }

    private function date(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : null;
    }

    public function index(Request $r): Response
    {
        $page = max(1, (int) $r->input('page', 1));
        [$f, $rows, $total] = $this->query($r, 50, ($page - 1) * 50);
        return view('gym/attendance/index', ['filters' => $f, 'rows' => $rows, 'total' => $total, 'page' => $page, 'per' => 50,
            'branches' => $this->staff()->branches()]);
    }

    public function export(Request $r): Response
    {
        [$f, $rows] = $this->query($r, null);
        app()->audit()->log('attendance.exported', null, null, null, ['from' => $f['from'], 'to' => $f['to'], 'rows' => count($rows)]);
        return $this->sheet('asistencias-' . today_local() . '.xlsx', ['Fecha y hora', 'Sucursal', 'Socio', 'Resultado', 'Medio', 'Registró', 'Detalle'],
            array_map(fn ($e) => [local_dt($e['created_at']), $e['branch_name'], $e['member_id'] ? '#' . $e['member_number'] . ' ' . $e['first_name'] . ' ' . $e['last_name'] : '—',
                label('access_result', $e['result']), label('access_method', $e['method']), $e['user_name'] ?? $e['device'] ?? '—', (string) $e['reasons']], $rows));
    }
}

/** Credencial digital del socio: generar, compartir y revocar el enlace. */
final class MemberCredentialController extends GymController
{
    public function create(Request $r, int $id): Response
    {
        $member = $this->service(MemberService::class)->find($id);
        $token = $this->service(AccessService::class)->createLink($id);
        $link = url('/portal/entrar?t=' . $token);
        // El enlace completo solo se muestra una vez (en la siguiente pantalla).
        session()->flash('credential_link', $link);
        $phone = preg_replace('/\D/', '', (string) ($member['whatsapp'] ?: $member['phone']));
        if ($phone !== '') {
            session()->flash('credential_wa', 'https://wa.me/52' . substr($phone, -10) . '?text=' . rawurlencode(
                'Hola ' . $member['first_name'] . ', esta es la app de ' . tenant()->organization()['name'] . ': '
                . (AccessService::qrEnabled(tenant()->organization()) ? 'tu QR de acceso, ' : '') . 'reservas de clases, pagos y recibos. Ábrela en tu celular y queda instalada como app: ' . $link));
        }
        flash('success', 'Enlace al portal generado. Cualquier enlace anterior quedó desactivado.');
        return redirect("/app/members/$id?tab=acceso");
    }

    public function revokeDevice(Request $r, int $id, int $device): Response
    {
        $d = $this->t()->one('SELECT * FROM member_devices WHERE id = :d AND member_id = :m AND organization_id = :org', ['d' => $device, 'm' => $id]);
        if (!$d) {
            throw new \App\Core\HttpException(404);
        }
        $this->t()->update('member_devices', ['revoked_at' => \App\Core\Database::now()], ['id' => $device]);
        app()->audit()->log('member.device_unlinked', 'member', $id, null, ['device' => $d['label']]);
        flash('success', 'Teléfono desvinculado. La próxima vez el socio deberá escribir su número.');
        return redirect("/app/members/$id?tab=acceso");
    }

    public function revoke(Request $r, int $id): Response
    {
        $this->service(AccessService::class)->revokeLinks($id);
        flash('success', 'Credencial revocada. El socio ya no podrá mostrar su QR hasta que generes una nueva.');
        return redirect("/app/members/$id?tab=acceso");
    }
}

/** Llaves de la API para dispositivos de acceso. */
final class ApiTokenController extends GymController
{
    public function index(Request $r): Response
    {
        return view('gym/settings_api', ['tokens' => $this->service(ApiTokenService::class)->all(), 'branches' => $this->allowedBranches(),
            'new_token' => session()->getFlash('new_token')]);
    }

    public function store(Request $r): Response
    {
        $abilities = $r->input('abilities', []);
        $token = $this->service(ApiTokenService::class)->create((string) $r->input('name', ''), (int) $r->input('branch_id'), is_array($abilities) ? $abilities : []);
        session()->flash('new_token', $token);
        flash('success', 'Llave creada. Cópiala ahora: no se volverá a mostrar.');
        return redirect('/app/settings/api');
    }

    public function revoke(Request $r, int $id): Response
    {
        $this->service(ApiTokenService::class)->revoke($id);
        flash('success', 'Llave revocada. El dispositivo dejará de funcionar de inmediato.');
        return redirect('/app/settings/api');
    }
}

/** Pantallas de registro de entrada (kiosco) por sucursal. */
final class KioskAdminController extends GymController
{
    private function svc(): \App\Domain\Access\KioskService
    {
        return $this->service(\App\Domain\Access\KioskService::class);
    }

    public function index(Request $r): Response
    {
        $kiosks = array_map(fn ($k) => $k + ['url' => $k['revoked_at'] ? null : $this->svc()->url($k)], $this->svc()->all());
        return view('gym/settings_kiosks', ['kiosks' => $kiosks, 'branches' => $this->allowedBranches(), 'org' => tenant()->organization()]);
    }

    public function store(Request $r): Response
    {
        $this->svc()->save(null, $r->body);
        flash('success', 'Pantalla creada. Ábrela en la tablet o televisión de la entrada.');
        return redirect('/app/settings/kiosks');
    }

    public function update(Request $r, int $id): Response
    {
        $this->svc()->save($id, $r->body);
        flash('success', 'Pantalla actualizada. Las pantallas abiertas toman el cambio al recargar.');
        return redirect('/app/settings/kiosks');
    }

    public function background(Request $r, int $id): Response
    {
        $this->t()->findOrFail('kiosks', $id);
        if ($r->input('remove')) {
            $this->svc()->setBackground($id, null);
            flash('success', 'Imagen de fondo quitada.');
            return redirect('/app/settings/kiosks');
        }
        $f = $r->files['background'] ?? null;
        $mimes = app()->config('uploads')['logo_mimes'];
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) && !app()->config('testing')) {
            throw new \DomainException('Selecciona una imagen.');
        }
        if ($f['size'] > 3 * 1024 * 1024) {
            throw new \DomainException('La imagen no puede pesar más de 3 MB.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        if (!isset($mimes[$mime]) || @getimagesize($f['tmp_name']) === false) {
            throw new \DomainException('Formato no permitido. Usa PNG, JPG o WEBP.');
        }
        $rel = 'kiosks/' . tenant()->id() . '/' . bin2hex(random_bytes(12)) . '.' . $mimes[$mime];
        $dir = app()->basePath . '/storage/app/private/' . dirname($rel);
        @mkdir($dir, 0750, true);
        $dest = app()->basePath . '/storage/app/private/' . $rel;
        if (!(app()->config('testing') ? copy($f['tmp_name'], $dest) : move_uploaded_file($f['tmp_name'], $dest))) {
            throw new \RuntimeException('No se pudo guardar el archivo');
        }
        $this->svc()->setBackground($id, $rel);
        flash('success', 'Imagen de fondo actualizada.');
        return redirect('/app/settings/kiosks');
    }

    public function revoke(Request $r, int $id): Response
    {
        $this->svc()->revoke($id);
        flash('success', 'Pantalla desactivada. Si estaba abierta, dejará de mostrar el código.');
        return redirect('/app/settings/kiosks');
    }

    /** Botón de recepción: abre la pantalla de la sucursal activa. */
    public function open(Request $r): Response
    {
        $b = tenant()->branchId();
        $k = $b ? $this->svc()->forBranch($b) : null;
        if (!$k) {
            flash('error', can('settings.update') ? 'Esta sucursal no tiene pantalla de registro. Créala aquí.' : 'Esta sucursal no tiene pantalla de registro. Pide al gerente que la cree en Configuración.');
            return redirect(can('settings.update') ? '/app/settings/kiosks' : '/app/reception');
        }
        return new Response('', 302, ['Location' => $this->svc()->url($k)]);
    }
}
