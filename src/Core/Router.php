<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Enrutador con grupos y middleware.
 * Rutas: '/app/branches/{id}' ; {id} solo acepta dígitos.
 */
final class Router
{
    private array $routes = [];
    private array $groupStack = [];

    public function get(string $path, array|callable $handler, array $mw = []): void
    {
        $this->add('GET', $path, $handler, $mw);
    }

    public function post(string $path, array|callable $handler, array $mw = []): void
    {
        $this->add('POST', $path, $handler, $mw);
    }

    public function group(string $prefix, array $mw, callable $fn): void
    {
        $this->groupStack[] = [$prefix, $mw];
        $fn($this);
        array_pop($this->groupStack);
    }

    private function add(string $method, string $path, array|callable $handler, array $mw): void
    {
        $prefix = '';
        $stack = [];
        foreach ($this->groupStack as [$p, $m]) {
            $prefix .= $p;
            $stack = array_merge($stack, $m);
        }
        $full = '/' . trim($prefix . $path, '/');
        // {id}, {member}…: dígitos. {token} y {key}: llaves hexadecimales (ligas de pago y webhooks), se pasan como texto.
        $regex = '#^' . preg_replace_callback('#\{(\w+)\}#', fn ($x) => in_array($x[1], ['token', 'key'], true) ? "(?P<{$x[1]}>[a-f0-9]{16,64})" : "(?P<{$x[1]}>\\d+)", $full) . '$#';
        $this->routes[] = [$method, $regex, $handler, array_merge($stack, $mw)];
    }

    /** @return array{0: array|callable, 1: array, 2: array} */
    public function match(Request $req): array
    {
        $allowed = false;
        foreach ($this->routes as [$method, $regex, $handler, $mw]) {
            if (preg_match($regex, $req->path, $m)) {
                if ($method !== $req->method) {
                    $allowed = true;
                    continue;
                }
                $params = [];
                foreach (array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY) as $k => $v) {
                    $params[$k] = in_array($k, ['token', 'key'], true) ? $v : (int) $v;
                }
                return [$handler, $params, $mw];
            }
        }
        throw new HttpException($allowed ? 405 : 404);
    }
}
