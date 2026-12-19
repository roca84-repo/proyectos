<?php
declare(strict_types=1);

namespace App\Core;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\Auth;
use App\Domain\Tenancy\TenantContext;
use Throwable;

/** Contenedor de servicios y núcleo HTTP. */
final class App
{
    private static ?App $instance = null;
    private array $services = [];
    private array $factories = [];
    public ?Request $request = null;

    public function __construct(public readonly string $basePath, private array $config)
    {
        self::$instance = $this;
        date_default_timezone_set('UTC');
    }

    public static function get(): self
    {
        return self::$instance ?? throw new \RuntimeException('App no inicializada');
    }

    public function config(string $key, mixed $default = null): mixed
    {
        $v = $this->config;
        foreach (explode('.', $key) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) {
                return $default;
            }
            $v = $v[$k];
        }
        return $v;
    }

    public function bind(string $id, callable $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->services[$id]);
    }

    public function make(string $id): mixed
    {
        if (!isset($this->services[$id])) {
            if (isset($this->factories[$id])) {
                $this->services[$id] = ($this->factories[$id])($this);
            } elseif (class_exists($id)) {
                $this->services[$id] = new $id();
            } else {
                throw new \RuntimeException("Servicio no registrado: $id");
            }
        }
        return $this->services[$id];
    }

    /** Reinicia los servicios con estado por petición (usado por las pruebas). */
    public function resetRequestState(): void
    {
        // Conserva solo servicios sin estado por petición.
        $keep = [\App\Core\Database::class, Router::class, \App\Core\Crypto::class, \App\Core\Mailer::class];
        $this->services = array_intersect_key($this->services, array_flip($keep));
    }

    public function handle(Request $req): Response
    {
        $this->request = $req;
        /** @var Session $session */
        $session = $this->make(Session::class);
        $session->start($req);
        try {
            [$handler, $params, $middleware] = $this->make(Router::class)->match($req);
            $core = function (Request $r) use ($handler, $params): Response {
                if (is_array($handler)) {
                    [$class, $method] = $handler;
                    $result = (new $class())->$method($r, ...array_values($params));
                } else {
                    $result = $handler($r, ...array_values($params));
                }
                return $result instanceof Response ? $result : new Response((string) $result);
            };
            $pipeline = array_reduce(
                array_reverse($middleware),
                fn (callable $next, string $mw) => function (Request $r) use ($mw, $next): Response {
                    [$class, $arg] = array_pad(explode(':', $mw, 2), 2, null);
                    $class = $this->config['middleware'][$class] ?? $class;
                    return (new $class())->handle($r, $next, $arg);
                },
                $core
            );
            $response = $pipeline($req);
        } catch (ValidationException $e) {
            if (str_starts_with($req->path, '/api/')) {
                $response = Response::json(['error' => 'datos_invalidos', 'fields' => $e->errors], 422);
                goto done;
            }
            $session->flash('errors', $e->errors);
            $session->flash('old', $e->old);
            $response = back($req->path);
        } catch (\DomainException $e) {
            if (str_starts_with($req->path, '/api/')) {
                $response = Response::json(['error' => 'regla_de_negocio', 'message' => $e->getMessage()], 409);
                goto done;
            }
            // Regla de negocio violada (límite de plan, último propietario, etc.): se informa y se regresa.
            $session->flash('status', ['type' => 'error', 'message' => $e->getMessage()]);
            $session->flash('old', array_diff_key($req->body, array_flip(['password', 'password_confirmation', '_token'])));
            $response = back($req->path);
        } catch (HttpException $e) {
            if ($e->status === 422 && $req->method === 'POST' && !str_starts_with($req->path, '/api/')) {
                $session->flash('status', ['type' => 'error', 'message' => $e->getMessage()]);
                $response = back($req->path);
            } else {
                $response = $this->errorResponse($e->status, $e->getMessage());
            }
        } catch (Throwable $e) {
            $this->log($e);
            $response = $this->errorResponse(500, $this->config('debug') ? $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() : '');
        }
        done:
        $auth = $this->make(Auth::class);
        if (str_starts_with($req->path, '/api/') || str_starts_with($req->path, '/credencial')
            || str_starts_with($req->path, '/registro') || str_starts_with($req->path, '/entrada') || str_starts_with($req->path, '/portal')) {
            // La API y la credencial pública no usan sesión ni cookies.
            unset($response->headers['X-Session-Id']);
            return $response;
        }
        if (!($req->attributes['session_revoked'] ?? false)) {
            $session->save($req, $auth->id());
        }
        $response->headers['X-Session-Id'] = $this->config('testing') ? $session->id() : ($response->headers['X-Session-Id'] ?? null);
        if ($response->headers['X-Session-Id'] === null) {
            unset($response->headers['X-Session-Id']);
        }
        return $response;
    }

    private function errorResponse(int $status, string $message): Response
    {
        if ($this->request && str_starts_with($this->request->path, '/api/')) {
            $codes = [401 => 'no_autenticado', 403 => 'sin_permiso', 404 => 'no_encontrado', 405 => 'metodo_no_permitido', 422 => 'datos_invalidos', 429 => 'demasiadas_solicitudes', 500 => 'error_interno'];
            return Response::json(['error' => $codes[$status] ?? 'error', 'message' => $message ?: ($codes[$status] ?? 'error')], $status);
        }
        $titles = [403 => 'No tienes permiso para esta acción', 404 => 'No encontrado', 405 => 'Método no permitido',
            419 => 'La página expiró, vuelve a intentarlo', 429 => 'Demasiados intentos', 500 => 'Ocurrió un error inesperado'];
        return new Response(View::render('errors/error', [
            'status' => $status,
            'title' => $titles[$status] ?? 'Error',
            'message' => $message,
        ]), $status);
    }

    public function log(Throwable|string $e): void
    {
        $dir = $this->basePath . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $msg = $e instanceof Throwable ? $e::class . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() : $e;
        @file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', '[' . gmdate('c') . '] ' . $msg . "\n", FILE_APPEND);
    }

    public function audit(): AuditLogger
    {
        return $this->make(AuditLogger::class);
    }
}
