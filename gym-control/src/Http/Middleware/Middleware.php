<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Identity\Gate;
use App\Domain\Tenancy\TenantContext;

/** Rechaza POST sin token CSRF válido. */
final class VerifyCsrf
{
    public function handle(Request $r, callable $next, ?string $arg): Response
    {
        if (!in_array($r->method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            $sent = (string) ($r->body['_token'] ?? $r->server['HTTP_X_CSRF_TOKEN'] ?? '');
            $real = (string) session()->get('_token', '');
            if ($real === '' || !hash_equals($real, $sent)) {
                throw new HttpException(419);
            }
        }
        return $next($r);
    }
}

final class Guest
{
    public function handle(Request $r, callable $next, ?string $arg): Response
    {
        if (auth()->check()) {
            return redirect(auth()->user()['is_superadmin'] ? '/saas' : '/app');
        }
        return $next($r);
    }
}

final class Authenticate
{
    public function handle(Request $r, callable $next, ?string $arg): Response
    {
        if (!auth()->check()) {
            session()->put('intended', $r->method === 'GET' ? $r->path : null);
            return redirect('/login');
        }
        return $next($r);
    }
}

/** Si el rol exige MFA y el usuario no lo ha activado, solo puede ir a configurarlo. */
final class EnsureMfa
{
    public function handle(Request $r, callable $next, ?string $arg): Response
    {
        $u = auth()->user();
        if ($u && !$u['mfa_enabled_at'] && auth()->mfaRequired($u)
            && !str_starts_with($r->path, '/account/mfa') && $r->path !== '/logout') {
            flash('warning', 'Tu rol requiere verificación en dos pasos. Actívala para continuar.');
            return redirect('/account/mfa');
        }
        return $next($r);
    }
}

final class SuperAdmin
{
    public function handle(Request $r, callable $next, ?string $arg): Response
    {
        if (!auth()->user()['is_superadmin']) {
            throw new HttpException(403);
        }
        tenant()->clear();
        return $next($r);
    }
}

/**
 * Fija la empresa desde el usuario autenticado (nunca desde la petición).
 * Calcula las sucursales permitidas y la sucursal activa.
 */
final class ResolveTenant
{
    public function handle(Request $r, callable $next, ?string $arg): Response
    {
        $u = auth()->user();
        if ($u['is_superadmin']) {
            return redirect('/saas');
        }
        $org = db()->one(
            'SELECT o.*, s.status AS subscription_status, s.ends_on AS subscription_ends_on FROM organizations o
             LEFT JOIN saas_subscriptions s ON s.id = o.current_subscription_id WHERE o.id = ?', [$u['organization_id']]);
        if (!$org || $org['status'] === 'cancelled') {
            auth()->logout();
            throw new HttpException(403, 'La cuenta de esta empresa está cancelada.');
        }
        $gate = app()->make(Gate::class);
        $all = $gate->allows($u, 'branches.all');
        $branchIds = $all
            ? array_column(db()->all("SELECT id FROM branches WHERE organization_id = ? AND deleted_at IS NULL AND status = 'active'", [$org['id']]), 'id')
            : array_column(db()->all("SELECT b.id FROM branch_user bu JOIN branches b ON b.id = bu.branch_id
                WHERE bu.user_id = ? AND bu.organization_id = ? AND b.deleted_at IS NULL AND b.status = 'active'", [$u['id'], $org['id']]), 'id');
        $branchIds = array_map('intval', $branchIds);
        $current = (int) session()->get('branch_id', 0);
        if (!in_array($current, $branchIds, true)) {
            $current = $branchIds[0] ?? null;
            session()->put('branch_id', $current);
        }
        /** @var TenantContext $ctx */
        $ctx = app()->make(TenantContext::class);
        $ctx->set($org, $branchIds, $all, $current);

        // Empresa suspendida: solo suscripción, soporte y cuenta personal.
        if ($org['status'] === 'suspended' && !preg_match('#^/app/(subscription|support)#', $r->path)) {
            flash('error', 'El servicio de tu empresa está suspendido. Revisa tu suscripción o contacta a soporte.');
            return redirect('/app/subscription');
        }
        return $next($r);
    }
}

/** Uso en rutas: 'can:branches.create' */
final class Authorize
{
    public function handle(Request $r, callable $next, ?string $permission): Response
    {
        if (!can((string) $permission)) {
            app()->audit()->log('auth.forbidden', null, null, null, ['permission' => $permission, 'path' => $r->path]);
            throw new HttpException(403);
        }
        return $next($r);
    }
}

/**
 * Autenticación de la API: "Authorization: Bearer gc_…".
 * La empresa y la sucursal salen de la llave, nunca de la petición. Uso: 'api:access.validate'.
 */
final class ApiAuth
{
    public function handle(Request $r, callable $next, ?string $ability): Response
    {
        $limiter = app()->make(\App\Core\RateLimiter::class);
        $ipKey = 'api-ip:' . $r->ip();
        if ($limiter->tooManyAttempts($ipKey, 120)) {
            throw new HttpException(429, 'Demasiadas solicitudes. Intenta en un minuto.');
        }
        $limiter->hit($ipKey, 60);
        $token = $r->bearerToken();
        $tok = $token ? app()->make(\App\Domain\Access\ApiTokenService::class)->find($token) : null;
        if (!$tok) {
            throw new HttpException(401, 'Llave de API inválida o revocada.');
        }
        $org = db()->one('SELECT * FROM organizations WHERE id = ?', [$tok['organization_id']]);
        $branch = db()->one("SELECT id FROM branches WHERE id = ? AND organization_id = ? AND status = 'active' AND deleted_at IS NULL", [$tok['branch_id'], $tok['organization_id']]);
        if (!$org || $org['status'] !== 'active' || !$branch) {
            throw new HttpException(403, 'La empresa o la sucursal de esta llave no está activa.');
        }
        $abilities = json_decode((string) $tok['abilities'], true) ?: [];
        if ($ability && !in_array($ability, $abilities, true)) {
            throw new HttpException(403, 'La llave no tiene el permiso ' . $ability . '.');
        }
        app()->make(TenantContext::class)->set($org, [(int) $tok['branch_id']], false, (int) $tok['branch_id']);
        $r->attributes['api_token'] = $tok;
        if (!$tok['last_used_at'] || strtotime($tok['last_used_at'] . ' UTC') < time() - 300) {
            db()->update('api_tokens', ['last_used_at' => \App\Core\Database::now()], ['id' => $tok['id']]);
        }
        return $next($r);
    }
}
