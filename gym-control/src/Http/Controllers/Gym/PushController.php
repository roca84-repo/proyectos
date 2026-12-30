<?php
declare(strict_types=1);

namespace App\Http\Controllers\Gym;

use App\Core\Request;
use App\Core\Response;
use App\Domain\Notifications\PushService;

/** Avisos del navegador (barra de Windows): activar en este equipo, probar y ajustar el resumen diario. */
final class PushController extends GymController
{
    private function push(): PushService
    {
        return $this->service(PushService::class);
    }

    public function index(Request $r): Response
    {
        $org = tenant()->id();
        return view('gym/push/index', ['key' => $this->push()->publicKey(), 'cfg' => $this->push()->settings($org),
            'devices' => $this->push()->devices($org, (int) auth()->user()['id'])]);
    }

    public function subscribe(Request $r): Response
    {
        $this->push()->subscribe(tenant()->id(), (int) auth()->user()['id'], (string) ($r->body['endpoint'] ?? ''), $r->userAgent());
        app()->audit()->log('push.subscribed', 'user', (int) auth()->user()['id']);
        return Response::json(['ok' => true]);
    }

    public function unsubscribe(Request $r): Response
    {
        $this->push()->unsubscribe((int) auth()->user()['id'], (string) ($r->body['endpoint'] ?? ''));
        return Response::json(['ok' => true]);
    }

    /** Manda a los equipos del usuario el resumen de hoy (o un aviso de que todo está en orden). */
    public function test(Request $r): Response
    {
        $org = tenant()->id();
        $items = $this->push()->digest($org, today_local(tenant()->organization()['timezone']));
        if (!$items) {
            $items = [['tag' => 'prueba', 'url' => '/app', 'title' => 'GYM CONTROL: aviso de prueba', 'body' => 'Todo en orden: hoy no hay mensualidades por vencer ni cumpleaños.']];
        }
        $n = $this->push()->queue($org, $items, (int) auth()->user()['id']);
        if ($n === 0) {
            return Response::json(['message' => 'No se pudo entregar el aviso. Activa los avisos en este equipo y vuelve a intentarlo.'], 422);
        }
        return Response::json(['message' => $n === 1 ? 'Aviso enviado. Debe aparecer en unos segundos en la esquina de la pantalla.' : "Aviso enviado a tus $n equipos."]);
    }

    public function settings(Request $r): Response
    {
        $this->push()->saveSettings(tenant()->id(), $r->body);
        app()->audit()->log('push.settings_updated', 'organization', tenant()->id());
        flash('success', 'Ajustes de avisos guardados.');
        return redirect('/app/push');
    }

    public function removeDevice(Request $r, int $id): Response
    {
        $this->push()->removeDevice(tenant()->id(), (int) auth()->user()['id'], $id);
        flash('success', 'Equipo quitado.');
        return redirect('/app/push');
    }
}
