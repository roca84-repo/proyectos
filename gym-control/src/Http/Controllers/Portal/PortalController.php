<?php
declare(strict_types=1);

namespace App\Http\Controllers\Portal;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Access\AccessService;
use App\Domain\Billing\BillingService;
use App\Domain\Billing\Receipt;
use App\Domain\Classes\ClassService;
use App\Domain\Memberships\MembershipService;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\TenantDb;
use App\Http\Controllers\Controller;

/**
 * Portal del socio (PWA). El socio entra con el enlace personal que le envía su gimnasio:
 * el enlace se guarda en una cookie segura de ese teléfono. Toda consulta se filtra por el socio y la empresa del enlace.
 */
final class PortalController extends Controller
{
    private ?array $link = null;

    private const COOKIE = 'gc_cred';

    /** Socio autenticado por su enlace. Sin enlace válido → pantalla de bienvenida. */
    private function member(Request $r): ?array
    {
        if ($this->link) {
            return $this->link;
        }
        $lim = app()->make(RateLimiter::class);
        if ($lim->tooManyAttempts('portal:' . $r->ip(), 240)) {
            throw new HttpException(429, 'Demasiadas solicitudes. Espera un minuto.');
        }
        $lim->hit('portal:' . $r->ip(), 60);
        $l = app()->make(AccessService::class)->linkByToken((string) $r->cookie(self::COOKIE));
        if (!$l || $l['org_status'] !== 'active' || $l['member_status'] === 'dropped') {
            return null;
        }
        $org = db()->one('SELECT * FROM organizations WHERE id = ?', [$l['organization_id']]);
        app()->make(TenantContext::class)->set($org, [], true, null);
        $l['member'] = db()->one('SELECT * FROM members WHERE id = ? AND organization_id = ?', [$l['member_id'], $l['organization_id']]);
        $l['org'] = $org;
        $l['token'] = (string) $r->cookie(self::COOKIE);
        return $this->link = $l;
    }

    private function require(Request $r): array
    {
        return $this->member($r) ?? throw new HttpException(401, 'Abre el enlace que te envió tu gimnasio.');
    }

    /** Token contra CSRF ligado al enlace del socio (el portal no usa sesión). */
    public static function csrf(array $l): string
    {
        return hash_hmac('sha256', 'portal-csrf|' . $l['token'], (string) app()->config('key'));
    }

    private function verifyCsrf(Request $r, array $l): void
    {
        if (!hash_equals(self::csrf($l), (string) $r->input('_pt', ''))) {
            throw new HttpException(419, 'La página expiró. Vuelve a intentarlo.');
        }
    }

    private function page(string $view, array $data, Request $r, int $status = 200): Response
    {
        $msg = fn (string $k) => is_string($r->query[$k] ?? null) ? mb_substr($r->query[$k], 0, 300) : null;
        $res = new Response(\App\Core\View::render('portal/' . $view, $data + ['l' => $this->link, 'path' => $r->path,
            'flashOk' => $msg('success'), 'flashErr' => $msg('error'), 'showQr' => $this->link && AccessService::qrEnabled($this->link['org']),
            'install' => ($r->query['instalar'] ?? null) === '1']), $status);
        $res->headers['Cache-Control'] = 'private, no-store';
        $res->headers['Referrer-Policy'] = 'no-referrer';
        $res->headers['X-Robots-Tag'] = 'noindex';
        return $res;
    }

    private function back(string $to, string $msg, string $type = 'success'): Response
    {
        return new Response('', 303, ['Location' => url($to . (str_contains($to, '?') ? '&' : '?') . $type . '=' . rawurlencode($msg))]);
    }

    // ---------- Entrada ----------

    /** Enlace que envía el gimnasio: guarda el acceso en este teléfono y entra. */
    public function enter(Request $r): Response
    {
        $t = (string) $r->input('t', '');
        $l = app()->make(AccessService::class)->linkByToken($t);
        if (!$l) {
            app()->make(RateLimiter::class)->hit('portal-bad:' . $r->ip(), 60);
            return $this->page('welcome', ['error' => 'Este enlace ya no es válido. Pide uno nuevo en recepción.'], $r, 404);
        }
        // Primera vez: se ofrece instalar el portal como app en el celular.
        $res = new Response('', 303, ['Location' => url('/portal?instalar=1')]);
        $res->cookie(self::COOKIE, $t, 400 * 86400);
        return $res;
    }

    public function logout(Request $r): Response
    {
        $l = $this->require($r);
        $this->verifyCsrf($r, $l);
        $res = new Response('', 303, ['Location' => url('/portal')]);
        $res->cookie(self::COOKIE, '', -3600);
        $res->cookie('gc_dev', '', -3600);
        return $res;
    }

    // ---------- Páginas ----------

    public function home(Request $r): Response
    {
        $l = $this->member($r);
        if (!$l) {
            return $this->page('welcome', [], $r);
        }
        $t = app()->make(TenantDb::class);
        $mid = (int) $l['member_id'];
        $mm = $t->one("SELECT mm.*, p.name AS plan_name FROM member_memberships mm JOIN membership_plans p ON p.id = mm.membership_plan_id
            WHERE mm.organization_id = :org AND mm.member_id = :m AND mm.status IN ('active','frozen') ORDER BY mm.ends_on DESC LIMIT 1", ['m' => $mid]);
        $balance = (float) $t->value("SELECT COALESCE(SUM(balance), 0) FROM receivables WHERE organization_id = :org AND member_id = :m AND status IN ('pending','partial')", ['m' => $mid]);
        $next = $t->all("SELECT k.id, k.status, s.starts_at, a.name AS activity, a.color, b.name AS branch FROM class_bookings k
            JOIN class_sessions s ON s.id = k.session_id JOIN activities a ON a.id = s.activity_id JOIN branches b ON b.id = s.branch_id
            WHERE k.organization_id = :org AND k.member_id = :m AND k.status IN ('booked','waitlist') AND s.starts_at > :now ORDER BY s.starts_at LIMIT 3",
            ['m' => $mid, 'now' => Database::now()]);
        $visits = (int) $t->value("SELECT COUNT(*) FROM access_events WHERE organization_id = :org AND member_id = :m AND result IN ('granted','authorized') AND created_at >= :since",
            ['m' => $mid, 'since' => gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
        $orgId = (int) $l['organization_id'];
        $canRenew = app()->make(\App\Domain\Integrations\IntegrationService::class)->enabled($orgId, 'mercadopago')
            && (bool) $t->value("SELECT 1 FROM membership_plans WHERE organization_id = :org AND status = 'active' AND online_sale = 1 AND price > 0 LIMIT 1");
        $loy = app()->make(\App\Domain\Loyalty\LoyaltyService::class);
        $points = $loy->rules($orgId)['enabled'] ? ['balance' => $loy->balance($orgId, $mid), 'rewards' => $loy->rewards($orgId, true)] : null;
        return $this->page('home', ['mm' => $mm, 'balance' => $balance, 'next' => $next, 'visits30' => $visits, 'canRenew' => $canRenew, 'points' => $points], $r);
    }

    /** «Renovar en línea»: abre la liga de pago del socio (elige plan y paga en Mercado Pago). */
    public function renew(Request $r): Response
    {
        $l = $this->require($r);
        $this->verifyCsrf($r, $l);
        $token = app()->make(\App\Domain\Payments\OnlinePaymentService::class)->linkFor((int) $l['organization_id'], (int) $l['member_id'], 'portal');
        return redirect('/pagar/' . $token);
    }

    private function requireQr(array $l): void
    {
        if (!AccessService::qrEnabled($l['org'])) {
            throw new HttpException(404, 'Tu gimnasio no usa QR de acceso: registra tu entrada en la pantalla de recepción.');
        }
    }

    public function qr(Request $r): Response
    {
        $this->requireQr($this->require($r));
        return $this->page('qr', [], $r);
    }

    public function qrCode(Request $r): Response
    {
        $l = $this->require($r);
        $this->requireQr($l);
        $res = Response::json(app()->make(AccessService::class)->issueQr($l));
        $res->headers['Cache-Control'] = 'no-store';
        return $res;
    }

    public function classes(Request $r): Response
    {
        $l = $this->require($r);
        $cs = app()->make(ClassService::class);
        $rules = $cs->rules();
        $today = today_local();
        $to = (new \DateTimeImmutable($today))->modify('+' . min(14, $rules['book_ahead_days']) . ' days')->format('Y-m-d');
        $branch = (int) $r->input('sucursal') ?: null;
        $branches = db()->all("SELECT id, name FROM branches WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY name", [$l['organization_id']]);
        if ($branch && !in_array($branch, array_map('intval', array_column($branches, 'id')), true)) {
            $branch = null;
        }
        $branch ??= (int) $l['member']['branch_id'];
        $sessions = array_filter($cs->sessions($today, $to, $branch, (int) $l['member_id']),
            fn ($s) => $s['status'] === 'scheduled' && strtotime($s['ends_at'] . ' UTC') > time());
        return $this->page('classes', ['sessions' => array_values($sessions), 'branches' => $branches, 'branch' => $branch, 'rules' => $rules,
            'tz' => new \DateTimeZone($l['org']['timezone'])], $r);
    }

    public function book(Request $r, int $id): Response
    {
        $l = $this->require($r);
        $this->verifyCsrf($r, $l);
        $cs = app()->make(ClassService::class);
        $s = $cs->session($id);
        try {
            $res = $cs->book($id, (int) $l['member_id'], 'portal');
        } catch (\DomainException $e) {
            return $this->back('/portal/clases?sucursal=' . $s['branch_id'], $e->getMessage(), 'error');
        }
        return $this->back('/portal/clases?sucursal=' . $s['branch_id'], $res['status'] === 'waitlist'
            ? "La clase está llena: quedaste en lista de espera (lugar {$res['position']}). Si se libera un lugar, entras automáticamente."
            : '¡Listo! Tu lugar está reservado.');
    }

    public function cancel(Request $r, int $id): Response
    {
        $l = $this->require($r);
        $this->verifyCsrf($r, $l);
        try {
            $status = app()->make(ClassService::class)->cancel($id, 'portal', (int) $l['member_id']);
        } catch (\DomainException $e) {
            return $this->back('/portal/clases', $e->getMessage(), 'error');
        }
        return $this->back('/portal/clases', $status === 'late_cancel'
            ? 'Reserva cancelada fuera de tiempo: se aplicó la política de cancelación tardía.' : 'Reserva cancelada.');
    }

    public function payments(Request $r): Response
    {
        $l = $this->require($r);
        $t = app()->make(TenantDb::class);
        return $this->page('payments', [
            'payments' => $t->all("SELECT p.id, p.folio, p.amount, p.paid_at, p.status, pm.name AS method FROM payments p JOIN payment_methods pm ON pm.id = p.payment_method_id
                WHERE p.organization_id = :org AND p.member_id = :m ORDER BY p.paid_at DESC LIMIT 60", ['m' => $l['member_id']]),
            'pending' => $t->all("SELECT folio, description, balance, due_on FROM receivables WHERE organization_id = :org AND member_id = :m AND status IN ('pending','partial') ORDER BY due_on",
                ['m' => $l['member_id']]),
        ], $r);
    }

    public function receipt(Request $r, int $id): Response
    {
        $l = $this->require($r);
        $p = app()->make(BillingService::class)->payment($id);
        if ((int) $p['member_id'] !== (int) $l['member_id']) {
            throw new HttpException(404);
        }
        return $this->page('receipt', ['p' => $p, 'org' => $l['org']], $r);
    }

    public function receiptPdf(Request $r, int $id): Response
    {
        $l = $this->require($r);
        $p = app()->make(BillingService::class)->payment($id);
        if ((int) $p['member_id'] !== (int) $l['member_id']) {
            throw new HttpException(404);
        }
        return new Response(Receipt::render($p, $l['org']), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="recibo-' . $p['folio'] . '.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function attendance(Request $r): Response
    {
        $l = $this->require($r);
        $t = app()->make(TenantDb::class);
        return $this->page('attendance', [
            'visits' => $t->all("SELECT e.created_at, b.name AS branch FROM access_events e JOIN branches b ON b.id = e.branch_id
                WHERE e.organization_id = :org AND e.member_id = :m AND e.result IN ('granted','authorized') ORDER BY e.id DESC LIMIT 60", ['m' => $l['member_id']]),
            'classes' => $t->all("SELECT k.status, s.starts_at, a.name AS activity FROM class_bookings k JOIN class_sessions s ON s.id = k.session_id JOIN activities a ON a.id = s.activity_id
                WHERE k.organization_id = :org AND k.member_id = :m AND k.status IN ('attended','no_show','late_cancel') ORDER BY s.starts_at DESC LIMIT 60", ['m' => $l['member_id']]),
        ], $r);
    }

    public function profile(Request $r): Response
    {
        $this->require($r);
        return $this->page('profile', [], $r);
    }

    public function saveProfile(Request $r): Response
    {
        $l = $this->require($r);
        $this->verifyCsrf($r, $l);
        $d = [];
        $errors = [];
        foreach (['phone' => 30, 'whatsapp' => 30, 'email' => 190, 'address' => 255, 'emergency_name' => 120, 'emergency_phone' => 30] as $k => $max) {
            $v = trim((string) $r->input($k, ''));
            if (mb_strlen($v) > $max) {
                $errors[] = 'Algún dato es demasiado largo.';
            }
            if ($k === 'email' && $v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Escribe un correo válido.';
            }
            if (in_array($k, ['phone', 'whatsapp', 'emergency_phone'], true) && $v !== '' && !preg_match('/^[0-9 +()\-]{7,30}$/', $v)) {
                $errors[] = 'Escribe teléfonos solo con números.';
            }
            $d[$k] = $v === '' ? null : ($k === 'email' ? mb_strtolower($v) : $v);
        }
        if ($errors) {
            return $this->back('/portal/perfil', $errors[0], 'error');
        }
        $old = array_intersect_key($l['member'], $d);
        app()->make(TenantDb::class)->update('members', $d + ['updated_at' => Database::now()], ['id' => $l['member_id']]);
        app()->audit()->log('member.self_updated', 'member', $l['member_id'], $old, $d, origin: 'portal');
        if ($r->input('comm') === '1') {
            app()->make(\App\Domain\Messaging\MessageService::class)->setConsent((int) $l['organization_id'], (int) $l['member_id'],
                $r->input('opt_in') === '1', 'portal', (array) $r->input('prefs', []));
        }
        return $this->back('/portal/perfil', 'Tus datos se actualizaron.');
    }

    // ---------- PWA ----------

    public function manifest(Request $r): Response
    {
        $l = $this->member($r);
        $name = $l ? $l['org']['name'] : 'Mi gimnasio';
        // El acceso directo abre el portal con el enlace del socio: así funciona aunque el celular guarde la app aparte del navegador.
        $start = $l ? url('/portal/entrar?t=' . $l['token']) : url('/portal');
        return new Response(json_encode([
            'id' => url('/portal'), 'name' => $name, 'short_name' => mb_substr($name, 0, 12), 'description' => 'Portal del socio de ' . $name,
            'start_url' => $start, 'scope' => url('/portal'), 'display' => 'standalone', 'orientation' => 'portrait',
            'background_color' => '#0b1020', 'theme_color' => '#0f2557', 'lang' => 'es-MX',
            'icons' => [
                ['src' => url('/portal/icon?s=192'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => url('/portal/icon?s=512'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => url('/portal/icon?s=512&m=1'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'private, no-store']);
    }

    /** Ícono de la app: el logotipo del gimnasio sobre fondo blanco (o el ícono genérico si no hay logotipo). */
    public function icon(Request $r): Response
    {
        $size = in_array((int) $r->input('s'), [180, 192, 512], true) ? (int) $r->input('s') : 192;
        $maskable = $r->input('m') === '1';
        $l = $this->member($r);
        $logo = $l && $l['org']['logo_path'] ? app()->basePath . '/storage/app/private/' . $l['org']['logo_path'] : null;
        if ($logo && is_file($logo) && function_exists('imagecreatetruecolor')) {
            $cache = app()->basePath . '/storage/app/private/icons/' . $l['organization_id'] . '-' . $size . ($maskable ? 'm' : '') . '-' . substr(sha1_file($logo), 0, 12) . '.png';
            if (!is_file($cache)) {
                $png = self::logoIcon($logo, $size, $maskable);
                if ($png !== null) {
                    @mkdir(dirname($cache), 0750, true);
                    @file_put_contents($cache, $png);
                }
            }
            if (is_file($cache)) {
                return new Response((string) file_get_contents($cache), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=86400']);
            }
        }
        return new Response((string) file_get_contents(app()->basePath . "/public/portal-icon-$size.png"), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=86400']);
    }

    private static function logoIcon(string $file, int $size, bool $maskable): ?string
    {
        $src = @imagecreatefromstring((string) file_get_contents($file));
        if (!$src) {
            return null;
        }
        $dst = imagecreatetruecolor($size, $size);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        $pad = (int) round($size * ($maskable ? 0.2 : 0.1));
        $box = $size - 2 * $pad;
        [$w, $h] = [imagesx($src), imagesy($src)];
        $scale = min($box / $w, $box / $h);
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        imagecopyresampled($dst, $src, (int) (($size - $nw) / 2), (int) (($size - $nh) / 2), 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagepng($dst);
        return (string) ob_get_clean();
    }

    public function serviceWorker(Request $r): Response
    {
        $assets = json_encode([asset('app.css'), asset('app.js'), asset('vendor/alpine.min.js')], JSON_UNESCAPED_SLASHES);
        $offline = json_encode(url('/portal/sin-conexion'));
        $js = <<<JS
// Portal del socio: guarda los archivos de diseño y muestra un aviso sin conexión. Los datos del socio nunca se guardan.
const CACHE = 'gc-portal-v1';
self.addEventListener('install', (e) => { e.waitUntil(caches.open(CACHE).then((c) => c.addAll([...$assets, $offline]))); self.skipWaiting(); });
self.addEventListener('activate', (e) => { e.waitUntil(caches.keys().then((ks) => Promise.all(ks.filter((k) => k !== CACHE).map((k) => caches.delete(k))))); self.clients.claim(); });
self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.pathname.includes('/assets/')) { e.respondWith(caches.match(req).then((r) => r || fetch(req))); return; }
  if (req.mode === 'navigate') { e.respondWith(fetch(req).catch(() => caches.match($offline))); }
});
JS;
        return new Response($js, 200, ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'no-cache', 'Service-Worker-Allowed' => (string) parse_url(url('/portal'), PHP_URL_PATH)]);
    }

    public function offline(Request $r): Response
    {
        return $this->page('offline', [], $r);
    }
}
