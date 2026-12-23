<?php
declare(strict_types=1);

namespace App\Http\Controllers\Gym;

use App\Core\Request;
use App\Core\Response;
use App\Domain\Messaging\NoticeService;

/** Avisos por WhatsApp sin costo: listas del día y ligas wa.me con el mensaje listo. */
final class NoticeController extends GymController
{
    private function svc(): NoticeService
    {
        return $this->service(NoticeService::class);
    }

    private static function days(string $kind, mixed $v): int
    {
        $def = ['por_vencer' => 7, 'vencidos' => 30, 'cumple' => 0][$kind];
        $max = ['por_vencer' => 30, 'vencidos' => 180, 'cumple' => 0][$kind];
        $n = (int) $v;
        return $n >= 1 && $n <= $max ? $n : $def;
    }

    public function index(Request $r): Response
    {
        $kind = isset(NoticeService::KINDS[(string) $r->input('tipo')]) ? (string) $r->input('tipo') : 'por_vencer';
        $days = self::days($kind, $r->input('dias'));
        $all = $r->input('todos') === '1';
        $list = $this->svc()->list($kind, $days, $all);
        $res = view('gym/notices/index', ['kind' => $kind, 'days' => $days, 'all' => $all, 'rows' => $list['rows'], 'hidden' => $list['hidden'],
            'counts' => $this->svc()->counts($kind === 'por_vencer' ? $days : 7, $kind === 'vencidos' ? $days : 30), 'templates' => $this->svc()->templates(), 'payLinks' => $this->svc()->payLinksAvailable()]);
        // Cada botón envía un formulario que redirige a WhatsApp: form-action debe permitirlo o el navegador no hace nada.
        $res->headers['Content-Security-Policy'] = "default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-eval'; "
            . "frame-ancestors 'none'; form-action 'self' https://wa.me https://api.whatsapp.com https://web.whatsapp.com whatsapp:; base-uri 'self'";
        return $res;
    }

    /** Registra el aviso y abre WhatsApp con el mensaje (el formulario se abre en otra pestaña). */
    public function send(Request $r): Response
    {
        $d = $this->validate($r, ['member_id' => 'required|int', 'kind' => 'required|in:por_vencer,vencidos,cumple']);
        return new Response('', 303, ['Location' => $this->svc()->send($d['member_id'], $d['kind']), 'Cache-Control' => 'no-store']);
    }

    public function templates(Request $r): Response
    {
        $d = $this->validate($r, ['por_vencer' => 'nullable|max:1000', 'vencidos' => 'nullable|max:1000', 'cumple' => 'nullable|max:1000', 'tipo' => 'nullable|max:20']);
        $this->svc()->saveTemplates($d);
        flash('success', 'Mensajes guardados.');
        return redirect('/app/notices' . (isset(NoticeService::KINDS[(string) $d['tipo']]) ? '?tipo=' . $d['tipo'] : ''));
    }
}
