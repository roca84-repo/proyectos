<?php
declare(strict_types=1);

namespace App\Http\Controllers\Gym;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Integrations\IntegrationService;
use App\Domain\Messaging\InboxService;

/** Bandeja de WhatsApp: conversaciones con quienes escriben al número del gimnasio. */
final class InboxController extends GymController
{
    private function inbox(): InboxService
    {
        return $this->service(InboxService::class);
    }

    public function index(Request $r): Response
    {
        $org = tenant()->id();
        $q = mb_substr(trim((string) $r->input('q')), 0, 60);
        $chats = $this->inbox()->chats($org, $q);
        $current = null;
        $messages = [];
        if ($id = (int) $r->input('chat')) {
            $current = $this->inbox()->chat($org, $id) ?? throw new HttpException(404);
            $messages = $this->inbox()->messages($org, $id);
            if ((int) $current['unread'] > 0) {
                $this->inbox()->markRead($org, $id);
                foreach ($chats as &$c) {
                    if ((int) $c['id'] === $id) {
                        $c['unread'] = 0;
                    }
                }
                unset($c);
            }
        }
        return view('gym/inbox/index', ['chats' => $chats, 'current' => $current, 'messages' => $messages, 'q' => $q,
            'stamp' => $this->inbox()->stamp($org), 'enabled' => $this->service(IntegrationService::class)->enabled($org, 'whatsapp')]);
    }

    /** Devuelve una huella para que la pantalla sepa si llegó algo nuevo. */
    public function stamp(Request $r): Response
    {
        $org = tenant()->id();
        return Response::json(['stamp' => $this->inbox()->stamp($org), 'unread' => $this->inbox()->unreadCount($org)]);
    }

    public function reply(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['body' => 'required|max:4096']);
        $org = tenant()->id();
        $res = $this->inbox()->reply($org, $id, (int) auth()->user()['id'], (string) $d['body']);
        app()->audit()->log('whatsapp.inbox_reply', 'whatsapp_chat', $id, null, ['ok' => $res['ok']]);
        if (!$res['ok']) {
            flash('error', 'Meta no envió la respuesta: ' . $res['error']);
        }
        return redirect('/app/inbox?chat=' . $id . '#fin');
    }
}
