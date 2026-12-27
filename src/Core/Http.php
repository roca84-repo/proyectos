<?php
declare(strict_types=1);

namespace App\Core;

final class Request
{
    public array $attributes = [];

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $body = [],
        public readonly array $server = [],
        public readonly array $files = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base)) ?: '/';
        }
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $body = $_POST;
        $server = $_SERVER;
        if (str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
            $raw = (string) file_get_contents('php://input', false, null, 0, 262144);
            $json = json_decode($raw, true);
            $body = is_array($json) ? $json : [];
            $server['GC_RAW_BODY'] = $raw;  // firmas de webhooks (se validan sobre los bytes exactos)
        }
        if ($method === 'POST' && isset($_POST['_method']) && is_string($_POST['_method'])) {
            $method = strtoupper((string) $_POST['_method']);
        }
        return new self($method, '/' . trim($path, '/'), $_GET, $body, $server, $_FILES);
    }

    public function input(string $key, mixed $default = null): mixed
    {
        $v = $this->body[$key] ?? $this->query[$key] ?? $default;
        return is_string($v) ? trim($v) : $v;
    }

    public function all(): array
    {
        return array_map(fn ($v) => is_string($v) ? trim($v) : $v, array_merge($this->query, $this->body));
    }

    public function ip(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function userAgent(): string
    {
        return substr((string) ($this->server['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }

    /** Cuerpo crudo de una petición JSON (para validar firmas). */
    public function raw(): string
    {
        return (string) ($this->server['GC_RAW_BODY'] ?? json_encode($this->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function header(string $name): string
    {
        return (string) ($this->server['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? '');
    }

    public function cookie(string $name): ?string
    {
        foreach (explode(';', (string) ($this->server['HTTP_COOKIE'] ?? '')) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === $name) {
                return urldecode($v);
            }
        }
        return null;
    }

    public function bearerToken(): ?string
    {
        $h = (string) ($this->server['HTTP_AUTHORIZATION'] ?? $this->server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+(\S+)$/i', $h, $m)) {
            return $m[1];
        }
        $k = $this->server['HTTP_X_API_KEY'] ?? null;
        return is_string($k) && $k !== '' ? $k : null;
    }

    public function isSecure(): bool
    {
        return ($this->server['HTTPS'] ?? '') === 'on'
            || ($this->server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }
}

final class Response
{
    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = [],
    ) {
    }

    public static function redirect(string $to, int $status = 302): self
    {
        return new self('', $status, ['Location' => url($to)]);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self(json_encode($data, JSON_UNESCAPED_UNICODE), $status, ['Content-Type' => 'application/json; charset=utf-8']);
    }

    /** @var array<string, array{0:string,1:int}> nombre => [valor, segundos] */
    public array $cookies = [];

    public function cookie(string $name, string $value, int $seconds): self
    {
        $this->cookies[$name] = [$value, $seconds];
        return $this;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->cookies as $name => [$value, $seconds]) {
            setcookie($name, $value, ['expires' => time() + $seconds, 'path' => '/', 'secure' => app()->config('env') === 'production' || (($_SERVER['HTTPS'] ?? '') === 'on'),
                'httponly' => true, 'samesite' => 'Lax']);
        }
        $defaults = [
            'Content-Type' => 'text/html; charset=utf-8',
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(self), geolocation=()',
            'Content-Security-Policy' => "default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-eval'; frame-ancestors 'none'; form-action 'self'; base-uri 'self'",
            // Las páginas con datos no se guardan en caché: tras cerrar sesión, «Atrás» no muestra información.
            'Cache-Control' => 'no-store, private',
        ];
        if (function_exists('header_remove')) {
            header_remove('X-Powered-By'); // no anunciar la versión de PHP
        }
        foreach ($this->headers + $defaults as $k => $v) {
            header("$k: $v");
        }
        echo $this->body;
    }
}

final class HttpException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message, $status);
    }
}

final class ValidationException extends \RuntimeException
{
    public function __construct(public readonly array $errors, public readonly array $old = [])
    {
        parent::__construct('Datos inválidos');
    }
}
