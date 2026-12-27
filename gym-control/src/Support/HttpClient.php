<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Cliente HTTP mínimo (cURL) para las APIs de Meta y Mercado Pago.
 * Las pruebas lo reemplazan por un doble que responde sin salir a internet.
 */
class HttpClient
{
    /**
     * @param array<string,string> $headers
     * @return array{status:int, body:string, json:?array, error:?string}
     */
    public function request(string $method, string $url, array $headers = [], ?array $json = null, int $timeout = 20): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'json' => null, 'error' => 'cURL no está disponible en el servidor'];
        }
        $h = ['Accept: application/json'];
        foreach ($headers as $k => $v) {
            $h[] = "$k: $v";
        }
        $ch = curl_init($url);
        $opts = [CURLOPT_CUSTOMREQUEST => strtoupper($method), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
        if ($json !== null) {
            $h[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $opts[CURLOPT_HTTPHEADER] = $h;
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $err = $body === false ? curl_error($ch) : null;
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $body = $body === false ? '' : (string) $body;
        $decoded = json_decode($body, true);
        return ['status' => $status, 'body' => $body, 'json' => is_array($decoded) ? $decoded : null, 'error' => $err];
    }
}
