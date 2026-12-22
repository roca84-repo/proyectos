<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Members\SignupService;
use App\Http\Controllers\Controller;

/**
 * Pre-registro público (sin sesión de personal): la persona llena sus datos desde su celular.
 * Protección: firma con marca de tiempo (caduca en 2 h y exige al menos 3 s de llenado), campo trampa y límite por IP.
 */
final class SignupController extends Controller
{
    private function svc(): SignupService
    {
        return app()->make(SignupService::class);
    }

    public static function sig(string $key, int $ts): string
    {
        return hash_hmac('sha256', "signup|$key|$ts", (string) app()->config('key'));
    }

    private function page(string $view, array $data, int $status = 200): Response
    {
        $r = view($view, $data);
        $r->status = $status;
        $r->headers['Cache-Control'] = 'no-store';
        $r->headers['Referrer-Policy'] = 'no-referrer';
        $r->headers['X-Robots-Tag'] = 'noindex';
        // Vista previa de las fotos (blob:/data:) y el lector de credenciales (Web Worker y WebAssembly del propio sitio).
        $r->headers['Content-Security-Policy'] = "default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; "
            . "script-src 'self' 'unsafe-eval' 'wasm-unsafe-eval'; worker-src 'self' blob:; media-src 'self' blob: mediastream:; connect-src 'self' data: blob:; frame-ancestors 'none'; form-action 'self'; base-uri 'self'";
        return $r;
    }

    private function org(string $key): array
    {
        return $this->svc()->orgForKey($key) ?? throw new HttpException(404, 'Esta liga de registro no existe o ya no está activa. Pide una nueva a tu gimnasio.');
    }

    public function show(Request $r, string $key): Response
    {
        $org = $this->svc()->orgForKey($key);
        if (!$org) {
            return $this->page('signup/closed', ['org' => null], 404);
        }
        $ts = time();
        return $this->page('signup/form', ['org' => $org, 'key' => $key, 'ts' => $ts, 'sig' => self::sig($key, $ts),
            'branches' => $this->svc()->branches((int) $org['id']), 'plans' => $this->svc()->plans((int) $org['id'])]);
    }

    public function store(Request $r, string $key): Response
    {
        $org = $this->org($key);
        $ts = (int) $r->input('ts');
        if (!hash_equals(self::sig($key, $ts), (string) $r->input('k')) || $ts < time() - 7200) {
            throw new HttpException(419, 'El formulario caducó; vuelve a abrir la liga.');
        }
        $lim = app()->make(RateLimiter::class);
        $rk = 'signup:' . $r->ip();
        if ($lim->tooManyAttempts($rk, 10)) {
            throw new HttpException(429, 'Demasiados registros desde esta conexión. Intenta más tarde.');
        }
        // Campo trampa o llenado instantáneo: se responde como si todo saliera bien, sin guardar.
        if ((string) $r->input('website') !== '' || time() - $ts < 3) {
            return redirect('/alta/' . $key . '/gracias');
        }
        $d = $this->validate($r, SignupService::RULES);
        $lim->hit($rk, 3600);
        $this->svc()->submit($org, $d, $r->ip(), $r->userAgent(), $r->files);
        return redirect('/alta/' . $key . '/gracias');
    }

    public function logo(Request $r, string $key): Response
    {
        $path = $this->org($key)['logo_path'];
        $file = $path ? app()->basePath . '/storage/app/private/' . $path : null;
        if (!$file || !is_file($file)) {
            throw new HttpException(404);
        }
        return new Response((string) file_get_contents($file), 200, [
            'Content-Type' => (new \finfo(FILEINFO_MIME_TYPE))->file($file), 'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /** Versión de la imagen para compartir: cambia si cambian el nombre o el logotipo (WhatsApp la guarda en caché). */
    public static function ogVersion(array $org): string
    {
        $logo = $org['logo_path'] ? app()->basePath . '/storage/app/private/' . $org['logo_path'] : null;
        return substr(md5($org['name'] . '|' . ($logo && is_file($logo) ? filemtime($logo) : 0) . '|' . (int) ($org['signup_id_scan'] ?? 0) . '|og4'), 0, 10);
    }

    /** Imagen Open Graph del pre-registro (1200×630) con el logotipo del gimnasio. */
    public function og(Request $r, string $key): Response
    {
        $org = $this->org($key);
        $ver = self::ogVersion($org);
        $cache = app()->basePath . '/storage/cache/og-signup-' . (int) $org['id'] . '-' . $ver . '.png';
        if (!is_file($cache)) {
            foreach (glob(app()->basePath . '/storage/cache/og-signup-' . (int) $org['id'] . '-*.png') ?: [] as $old) {
                @unlink($old);
            }
            $logo = $org['logo_path'] ? app()->basePath . '/storage/app/private/' . $org['logo_path'] : null;
            @file_put_contents($cache, \App\Support\OgImage::render($logo, ['title' => $org['name'], 'badge' => 'Registro en línea',
                'lines' => !empty($org['signup_id_scan']) ? ['Date de alta desde tu celular.', 'Toma foto a tu INE y listo.'] : ['Date de alta desde tu celular', 'en menos de 2 minutos.']]));
        }
        return new Response((string) file_get_contents($cache), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=86400']);
    }

    public function thanks(Request $r, string $key): Response
    {
        return $this->page('signup/thanks', ['org' => $this->org($key), 'key' => $key]);
    }
}
