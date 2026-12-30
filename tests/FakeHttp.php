<?php
declare(strict_types=1);

namespace Tests;

use App\Support\HttpClient;

/** Doble del cliente HTTP: responde según reglas por método y URL, y registra cada petición. Nunca sale a internet. */
final class FakeHttp extends HttpClient
{
    public static ?self $i = null;
    /** @var list<array{method:string,url:string,headers:array,json:?array}> */
    public array $log = [];
    /** @var list<array{0:string,1:string,2:callable|array}> */
    private array $rules = [];

    public static function get(): self
    {
        return self::$i ??= new self();
    }

    /** $pattern: expresión regular sobre la URL. $response: [status, json] o función que recibe (json enviado, url). */
    public function on(string $method, string $pattern, callable|array $response): void
    {
        array_unshift($this->rules, [$method, $pattern, $response]);
    }

    public function reset(): void
    {
        $this->rules = [];
        $this->log = [];
    }

    public function request(string $method, string $url, array $headers = [], ?array $json = null, int $timeout = 20): array
    {
        $this->log[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'json' => $json];
        foreach ($this->rules as [$m, $pattern, $resp]) {
            if ($m === $method && preg_match($pattern, $url)) {
                [$status, $body] = is_callable($resp) ? $resp($json, $url) : $resp;
                return ['status' => $status, 'body' => is_string($body) ? $body : json_encode($body), 'json' => is_array($body) ? $body : null, 'error' => null];
            }
        }
        return ['status' => 0, 'body' => '', 'json' => null, 'error' => 'sin red en pruebas'];
    }

    public function last(string $pattern): ?array
    {
        foreach (array_reverse($this->log) as $r) {
            if (preg_match($pattern, $r['url'])) {
                return $r;
            }
        }
        return null;
    }
}
