<?php
declare(strict_types=1);

use App\Core\App;
use App\Core\Database;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Domain\Identity\Auth;
use App\Domain\Identity\Gate;
use App\Domain\Tenancy\TenantContext;

function app(): App
{
    return App::get();
}

function db(): Database
{
    return App::get()->make(Database::class);
}

function session(): Session
{
    return App::get()->make(Session::class);
}

function auth(): Auth
{
    return App::get()->make(Auth::class);
}

function tenant(): TenantContext
{
    return App::get()->make(TenantContext::class);
}

function e(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = '/'): string
{
    if (preg_match('#^https?://#', $path)) {
        return $path;
    }
    return rtrim((string) app()->config('url_base', ''), '/') . '/' . ltrim($path, '/');
}

function asset(string $path): string
{
    $file = app()->basePath . '/public/assets/' . $path;
    $v = is_file($file) ? substr(md5((string) filemtime($file)), 0, 8) : '0';
    return url('assets/' . $path) . '?v=' . $v;
}

function view(string $template, array $data = []): Response
{
    return new Response(View::render($template, $data));
}

function redirect(string $to): Response
{
    return Response::redirect($to);
}

/** Regresa a la página anterior solo si es del mismo sitio. */
function back(string $fallback = '/'): Response
{
    $ref = (string) (app()->request?->server['HTTP_REFERER'] ?? '');
    $host = (string) (app()->request?->server['HTTP_HOST'] ?? '');
    if ($ref !== '' && parse_url($ref, PHP_URL_HOST) === $host) {
        return new Response('', 302, ['Location' => $ref]);
    }
    return redirect($fallback);
}

function flash(string $type, string $message): void
{
    session()->flash('status', ['type' => $type, 'message' => $message]);
}

function csrf_token(): string
{
    $t = session()->get('_token');
    if (!$t) {
        $t = bin2hex(random_bytes(32));
        session()->put('_token', $t);
    }
    return $t;
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">';
}

function method_field(string $m): string
{
    return '<input type="hidden" name="_method" value="' . e($m) . '">';
}

function old(string $key, mixed $default = ''): mixed
{
    $old = session()->getFlash('old', []);
    return array_key_exists($key, $old) ? $old[$key] : $default;
}

function error(string $key): ?string
{
    return session()->getFlash('errors', [])[$key] ?? null;
}

function can(string $permission): bool
{
    return App::get()->make(Gate::class)->allows(auth()->user(), $permission);
}

/** "Lun 22/12 · 07:00" (o "Lunes 22/12" sin hora). */
function fmt_day(DateTimeInterface $d, bool $withTime = true): string
{
    $short = [1 => 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
    $long = [1 => 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];
    $n = (int) $d->format('N');
    return $withTime ? $short[$n] . ' ' . $d->format('d/m · H:i') : $long[$n] . ' ' . $d->format('d/m');
}

function money(mixed $amount, string $currency = 'MXN'): string
{
    return '$' . number_format((float) $amount, 2, '.', ',') . ($currency !== 'MXN' ? ' ' . $currency : '');
}

/** Convierte un TIMESTAMP UTC a la zona horaria de la empresa (o la del sistema). */
function local_dt(?string $utc, string $format = 'd/m/Y H:i'): string
{
    if (!$utc) {
        return '—';
    }
    $tz = tenant()->has() ? tenant()->organization()['timezone'] : (string) app()->config('display_timezone', 'America/Mexico_City');
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($tz))->format($format);
}

function local_date(?string $date): string
{
    return $date ? (new DateTimeImmutable($date))->format('d/m/Y') : '—';
}

function today_local(?string $tz = null): string
{
    $tz ??= tenant()->has() ? tenant()->organization()['timezone'] : 'America/Mexico_City';
    return (new DateTimeImmutable('now', new DateTimeZone($tz)))->format('Y-m-d');
}

function label(string $group, ?string $value): string
{
    return (string) (app()->config("labels.$group.$value") ?? $value ?? '—');
}

function abort(int $status, string $message = ''): never
{
    throw new App\Core\HttpException($status, $message);
}
