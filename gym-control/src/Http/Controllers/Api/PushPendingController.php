<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Domain\Notifications\PushService;

/** Lo llama el service worker del navegador al recibir un aviso: devuelve el contenido pendiente de ese equipo. */
final class PushPendingController
{
    public function pending(Request $r): Response
    {
        $endpoint = (string) ($r->body['endpoint'] ?? '');
        $items = strlen($endpoint) > 20 && strlen($endpoint) <= 1000 ? app()->make(PushService::class)->pending($endpoint) : [];
        $res = Response::json(['items' => $items]);
        $res->headers['Cache-Control'] = 'no-store';
        return $res;
    }
}
