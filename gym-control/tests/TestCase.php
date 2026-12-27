<?php
declare(strict_types=1);

namespace Tests;

use App\Core\App;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;

/** Cliente HTTP simulado: conserva la sesión como un navegador. */
final class Client
{
    public ?string $sessionId = null;
    public ?Response $last = null;

    public function __construct(private App $app, public string $ip = '10.0.0.1')
    {
    }

    public function request(string $method, string $path, array $data = [], array $files = []): Response
    {
        $this->app->resetRequestState();
        if ($method === 'POST' && !array_key_exists('_token', $data)) {
            $data['_token'] = $this->csrf();
        }
        [$p, $qs] = array_pad(explode('?', $path, 2), 2, '');
        parse_str($qs, $query);
        $req = new Request($method, $p, $query, $method === 'POST' ? $data : [], [
            'REMOTE_ADDR' => $this->ip, 'HTTP_USER_AGENT' => 'PruebasGymControl', 'HTTP_HOST' => 'localhost',
        ], $files);
        $req->attributes['session_id'] = $this->sessionId;
        $res = $this->app->handle($req);
        $this->sessionId = $res->headers['X-Session-Id'] ?? $this->sessionId;
        return $this->last = $res;
    }

    public function get(string $path): Response
    {
        return $this->request('GET', $path);
    }

    public function post(string $path, array $data = [], array $files = []): Response
    {
        return $this->request('POST', $path, $data, $files);
    }

    /** Obtiene (o genera visitando una página) el token CSRF de la sesión. */
    public function csrf(): string
    {
        $payload = $this->sessionId ? $this->app->make(Database::class)->value('SELECT payload FROM sessions WHERE id = ?', [$this->sessionId]) : null;
        $token = $payload ? (json_decode($payload, true)['_token'] ?? null) : null;
        if (!$token) {
            $this->get('/login');
            $payload = $this->app->make(Database::class)->value('SELECT payload FROM sessions WHERE id = ?', [$this->sessionId]);
            $token = json_decode((string) $payload, true)['_token'] ?? '';
        }
        return (string) $token;
    }

    public function login(string $email, string $password = 'Clave12345678'): Response
    {
        return $this->post('/login', ['email' => $email, 'password' => $password]);
    }

    public function flash(): ?array
    {
        $payload = $this->app->make(Database::class)->value('SELECT payload FROM sessions WHERE id = ?', [$this->sessionId]);
        return json_decode((string) $payload, true)['_flash_new']['status'] ?? null;
    }
}

abstract class TestCase
{
    public static array $failures = [];
    public static int $assertions = 0;
    protected App $app;
    protected Database $db;

    public function __construct()
    {
        $this->app = App::get();
        $this->db = $this->app->make(Database::class);
    }

    protected function client(string $ip = '10.0.0.1'): Client
    {
        return new Client($this->app, $ip);
    }

    protected function assertTrue(bool $cond, string $msg): void
    {
        self::$assertions++;
        if (!$cond) {
            throw new AssertionFailed($msg);
        }
    }

    protected function assertSame(mixed $expected, mixed $actual, string $msg): void
    {
        $this->assertTrue($expected === $actual, $msg . ' (esperado ' . var_export($expected, true) . ', obtenido ' . var_export($actual, true) . ')');
    }

    protected function assertStatus(int $status, Response $r, string $msg): void
    {
        $this->assertSame($status, $r->status, $msg);
    }

    protected function assertRedirect(string $to, Response $r, string $msg): void
    {
        $loc = (string) ($r->headers['Location'] ?? '');
        $this->assertTrue(in_array($r->status, [301, 302], true) && str_ends_with(parse_url($loc, PHP_URL_PATH) ?: '', $to), "$msg (redirección a '$loc', estado {$r->status})");
    }

    protected function assertThrows(callable $fn, string $class, string $msg): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->assertTrue($e instanceof $class, "$msg (lanzó " . $e::class . ': ' . $e->getMessage() . ')');
            return;
        }
        $this->assertTrue(false, "$msg (no lanzó excepción)");
    }
}

final class AssertionFailed extends \RuntimeException
{
}
