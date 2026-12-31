<?php
declare(strict_types=1);

namespace App\Domain\Messaging;

use App\Core\Database;
use App\Domain\Integrations\IntegrationService;

/**
 * Bandeja de WhatsApp: guarda lo que los clientes escriben al número del gimnasio (webhook de Meta)
 * y permite responder con texto libre dentro de la ventana de 24 horas que marca WhatsApp.
 */
final class InboxService
{
    public const WINDOW_HOURS = 24;
    public const MAX_TEXT = 4096;

    private const TYPE_LABELS = ['image' => '[Imagen]', 'audio' => '[Audio]', 'voice' => '[Nota de voz]', 'video' => '[Video]', 'document' => '[Documento]',
        'sticker' => '[Sticker]', 'location' => '[Ubicación]', 'contacts' => '[Contacto]', 'reaction' => '[Reacción]', 'unsupported' => '[Mensaje no compatible]'];

    /** @var list<int> Conversaciones que recibieron mensajes en el último ingest() (para avisar al personal). */
    public array $touchedChats = [];

    public function __construct(private Database $db, private IntegrationService $integrations, private WhatsApp $wa)
    {
    }

    /** Procesa los mensajes entrantes de un aviso de Meta. Devuelve cuántos mensajes nuevos guardó. */
    public function ingest(int $orgId, array $payload): int
    {
        $n = 0;
        $this->touchedChats = [];
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $ch) {
                $value = $ch['value'] ?? [];
                $names = [];
                foreach ($value['contacts'] ?? [] as $c) {
                    $names[(string) ($c['wa_id'] ?? '')] = (string) ($c['profile']['name'] ?? '');
                }
                foreach ($value['messages'] ?? [] as $m) {
                    $n += $this->store($orgId, $m, $names);
                }
            }
        }
        return $n;
    }

    private function store(int $orgId, array $m, array $names): int
    {
        $from = preg_replace('/\D/', '', (string) ($m['from'] ?? ''));
        $wamid = (string) ($m['id'] ?? '');
        if ($from === '' || strlen($from) > 20 || $wamid === '') {
            return 0;
        }
        if ($this->db->value('SELECT id FROM whatsapp_chat_messages WHERE organization_id = ? AND provider_message_id = ?', [$orgId, $wamid])) {
            return 0; // Meta reenvía avisos: no duplicar.
        }
        [$type, $body] = $this->content($m);
        [$mediaId, $mediaMime, $mediaName] = $this->media($m);
        $ts = (int) ($m['timestamp'] ?? 0);
        $at = $ts > 0 && $ts <= time() + 300 ? gmdate('Y-m-d H:i:s', $ts) : Database::now();
        $now = Database::now();
        $name = mb_substr(trim($names[$from] ?? ''), 0, 120) ?: null;
        $preview = mb_substr($body, 0, 200);
        return (int) $this->db->transaction(function () use ($orgId, $from, $wamid, $type, $body, $at, $now, $name, $preview, $mediaId, $mediaMime, $mediaName) {
            $chat = $this->db->one('SELECT id, member_id FROM whatsapp_chats WHERE organization_id = ? AND wa_id = ? FOR UPDATE', [$orgId, $from]);
            if (!$chat) {
                $chatId = $this->db->insert('whatsapp_chats', ['organization_id' => $orgId, 'wa_id' => $from, 'contact_name' => $name,
                    'member_id' => $this->findMember($orgId, $from), 'last_message_at' => $at, 'last_inbound_at' => $at, 'last_preview' => $preview,
                    'unread' => 1, 'created_at' => $now, 'updated_at' => $now]);
            } else {
                $chatId = (int) $chat['id'];
                $this->db->query('UPDATE whatsapp_chats SET unread = unread + 1, last_preview = ?, contact_name = COALESCE(?, contact_name),
                    member_id = COALESCE(member_id, ?), last_message_at = GREATEST(last_message_at, ?), last_inbound_at = GREATEST(COALESCE(last_inbound_at, ?), ?),
                    updated_at = ? WHERE id = ?', [$preview, $name, $chat['member_id'] ? null : $this->findMember($orgId, $from), $at, $at, $at, $now, $chatId]);
            }
            $this->db->insert('whatsapp_chat_messages', ['organization_id' => $orgId, 'chat_id' => $chatId, 'direction' => 'in', 'type' => $type,
                'body' => $body, 'media_id' => $mediaId, 'media_mime' => $mediaMime, 'media_name' => $mediaName,
                'provider_message_id' => $wamid, 'status' => 'received', 'created_at' => $at, 'updated_at' => $now]);
            $this->touchedChats[] = (int) $chatId;
            return 1;
        });
    }

    private const MEDIA_TYPES = ['image', 'document', 'audio', 'voice', 'video', 'sticker'];
    public const MAX_MEDIA = 20 * 1024 * 1024;

    /** @return array{0:?string,1:?string,2:?string} id, tipo MIME y nombre del archivo, si el mensaje trae uno. */
    private function media(array $m): array
    {
        $type = (string) ($m['type'] ?? '');
        if (!in_array($type, self::MEDIA_TYPES, true) || empty($m[$type]['id'])) {
            return [null, null, null];
        }
        $name = isset($m[$type]['filename']) ? mb_substr(basename(str_replace('\\', '/', (string) $m[$type]['filename'])), 0, 200) : null;
        return [mb_substr((string) $m[$type]['id'], 0, 128), mb_substr((string) ($m[$type]['mime_type'] ?? ''), 0, 100) ?: null, $name ?: null];
    }

    /** @return array{0:string,1:string} Tipo y texto visible del mensaje. */
    private function content(array $m): array
    {
        $type = preg_replace('/[^a-z_]/', '', (string) ($m['type'] ?? 'unsupported')) ?: 'unsupported';
        $text = match ($type) {
            'text' => (string) ($m['text']['body'] ?? ''),
            'button' => (string) ($m['button']['text'] ?? ''),
            'interactive' => (string) ($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? ''),
            'reaction' => trim('[Reacción] ' . ($m['reaction']['emoji'] ?? '')),
            'location' => trim('[Ubicación] ' . ($m['location']['name'] ?? '') . ' ' . ($m['location']['address'] ?? '')),
            default => trim((self::TYPE_LABELS[$type] ?? '[' . $type . ']') . ' ' . ($m[$type]['caption'] ?? '')),
        };
        return [mb_substr($type, 0, 20), mb_substr($text !== '' ? $text : '[Mensaje vacío]', 0, self::MAX_TEXT)];
    }

    /** Socio cuyo WhatsApp o teléfono termina en los mismos 10 dígitos. */
    private function findMember(int $orgId, string $waId): ?int
    {
        $last10 = substr($waId, -10);
        if (strlen($last10) < 10) {
            return null;
        }
        $rows = $this->db->all('SELECT id, whatsapp, phone FROM members WHERE organization_id = ? AND (whatsapp LIKE ? OR phone LIKE ?) ORDER BY id DESC LIMIT 20',
            [$orgId, '%' . substr($last10, -4), '%' . substr($last10, -4)]);
        foreach ($rows as $r) {
            foreach ([$r['whatsapp'], $r['phone']] as $p) {
                if ($p && substr(preg_replace('/\D/', '', (string) $p), -10) === $last10) {
                    return (int) $r['id'];
                }
            }
        }
        return null;
    }

    /** Actualiza el estado (entregado/leído/falló) de las respuestas enviadas desde la bandeja. */
    public function applyStatuses(int $orgId, array $payload): int
    {
        $order = ['sent' => 1, 'delivered' => 2, 'read' => 3];
        $n = 0;
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $ch) {
                foreach ($ch['value']['statuses'] ?? [] as $st) {
                    $row = $this->db->one("SELECT id, status FROM whatsapp_chat_messages WHERE organization_id = ? AND provider_message_id = ? AND direction = 'out'",
                        [$orgId, (string) ($st['id'] ?? '')]);
                    if (!$row) {
                        continue;
                    }
                    $new = (string) ($st['status'] ?? '');
                    if ($new === 'failed') {
                        $err = $st['errors'][0] ?? [];
                        $this->db->update('whatsapp_chat_messages', ['status' => 'failed', 'error' => mb_substr(trim(($err['code'] ?? '') . ' ' . ($err['title'] ?? $err['message'] ?? '')), 0, 500),
                            'updated_at' => Database::now()], ['id' => $row['id']]);
                        $n++;
                    } elseif (isset($order[$new]) && ($order[$row['status']] ?? 0) < $order[$new]) {
                        $this->db->update('whatsapp_chat_messages', ['status' => $new, 'updated_at' => Database::now()], ['id' => $row['id']]);
                        $n++;
                    }
                }
            }
        }
        return $n;
    }

    /** @return list<array<string,mixed>> */
    public function chats(int $orgId, string $search = '', int $limit = 100): array
    {
        $w = 'c.organization_id = ?';
        $p = [$orgId];
        if (($search = trim($search)) !== '') {
            $w .= ' AND (c.contact_name LIKE ? OR c.wa_id LIKE ? OR CONCAT(mb.first_name, \' \', mb.last_name) LIKE ?)';
            $like = '%' . addcslashes($search, '%_\\') . '%';
            array_push($p, $like, '%' . preg_replace('/\D/', '', $search) . '%', $like);
        }
        return $this->db->all('SELECT c.*, CONCAT(mb.first_name, \' \', mb.last_name) AS member_name, mb.member_number FROM whatsapp_chats c
            LEFT JOIN members mb ON mb.id = c.member_id WHERE ' . $w . ' ORDER BY c.last_message_at DESC, c.id DESC LIMIT ' . max(1, min(300, $limit)), $p);
    }

    public function chat(int $orgId, int $chatId): ?array
    {
        return $this->db->one('SELECT c.*, CONCAT(mb.first_name, \' \', mb.last_name) AS member_name, mb.member_number FROM whatsapp_chats c
            LEFT JOIN members mb ON mb.id = c.member_id WHERE c.organization_id = ? AND c.id = ?', [$orgId, $chatId]);
    }

    /** @return list<array<string,mixed>> Últimos mensajes de la conversación, del más viejo al más nuevo. */
    public function messages(int $orgId, int $chatId, int $limit = 200): array
    {
        $rows = $this->db->all('SELECT m.*, u.name AS user_name FROM whatsapp_chat_messages m LEFT JOIN users u ON u.id = m.user_id
            WHERE m.organization_id = ? AND m.chat_id = ? ORDER BY m.id DESC LIMIT ' . max(1, min(500, $limit)), [$orgId, $chatId]);
        return array_reverse($rows);
    }

    public function markRead(int $orgId, int $chatId): void
    {
        $this->db->query('UPDATE whatsapp_chats SET unread = 0 WHERE organization_id = ? AND id = ? AND unread > 0', [$orgId, $chatId]);
    }

    public function unreadCount(int $orgId): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM whatsapp_chats WHERE organization_id = ? AND unread > 0', [$orgId]);
    }

    /**
     * Archivo de un mensaje recibido: lo baja de Meta la primera vez y lo guarda en el servidor (privado).
     * @return array{file:string, mime:string, name:string}
     */
    public function mediaFile(int $orgId, int $messageId, string $basePath): array
    {
        $m = $this->db->one('SELECT id, chat_id, type, media_id, media_mime, media_name, media_path FROM whatsapp_chat_messages
            WHERE organization_id = ? AND id = ? AND media_id IS NOT NULL', [$orgId, $messageId]) ?? throw new \DomainException('Ese mensaje no trae archivo.');
        $root = $basePath . '/storage/app/private/';
        if (!$m['media_path'] || !is_file($root . $m['media_path'])) {
            $cfg = $this->integrations->get($orgId, 'whatsapp');
            if (empty($cfg['secrets']['access_token'])) {
                throw new \DomainException('WhatsApp no está configurado.');
            }
            $res = $this->wa->downloadMedia((string) $cfg['secrets']['access_token'], (string) $m['media_id'], self::MAX_MEDIA);
            if (!$res['ok']) {
                throw new \DomainException($res['error']);
            }
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($res['body']) ?: ($res['mime'] ?: 'application/octet-stream');
            $rel = 'whatsapp/' . $orgId . '/' . gmdate('Y/m') . '/' . bin2hex(random_bytes(12));
            @mkdir(dirname($root . $rel), 0750, true);
            file_put_contents($root . $rel, $res['body'], LOCK_EX);
            $this->db->update('whatsapp_chat_messages', ['media_path' => $rel, 'media_mime' => mb_substr($mime, 0, 100), 'media_size' => strlen($res['body'])], ['id' => $m['id']]);
            $m['media_path'] = $rel;
            $m['media_mime'] = $mime;
        }
        $mime = (string) ((new \finfo(FILEINFO_MIME_TYPE))->file($root . $m['media_path']) ?: $m['media_mime']);
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3',
            'video/mp4' => 'mp4'][$mime] ?? 'bin';
        return ['file' => $root . $m['media_path'], 'mime' => $mime, 'name' => $m['media_name'] ?: ('whatsapp-' . $m['id'] . '.' . $ext)];
    }

    /** Elimina una conversación con todos sus mensajes y los archivos guardados. Si la persona vuelve a escribir, se abre una nueva. */
    public function deleteChat(int $orgId, int $chatId, string $basePath): array
    {
        $chat = $this->chat($orgId, $chatId) ?? throw new \DomainException('La conversación no existe.');
        $root = $basePath . '/storage/app/private/';
        foreach ($this->db->all('SELECT media_path FROM whatsapp_chat_messages WHERE organization_id = ? AND chat_id = ? AND media_path IS NOT NULL', [$orgId, $chatId]) as $m) {
            if (!str_contains((string) $m['media_path'], '..') && is_file($root . $m['media_path'])) {
                @unlink($root . $m['media_path']);
            }
        }
        $n = (int) $this->db->value('SELECT COUNT(*) FROM whatsapp_chat_messages WHERE organization_id = ? AND chat_id = ?', [$orgId, $chatId]);
        $this->db->transaction(function () use ($orgId, $chatId) {
            $this->db->query('DELETE FROM whatsapp_chat_messages WHERE organization_id = ? AND chat_id = ?', [$orgId, $chatId]);
            $this->db->query('DELETE FROM whatsapp_chats WHERE organization_id = ? AND id = ?', [$orgId, $chatId]);
        });
        return ['wa_id' => $chat['wa_id'], 'messages' => $n];
    }

    /** Huella para saber si llegó algo nuevo sin recargar todo. */
    public function stamp(int $orgId): string
    {
        $r = $this->db->one('SELECT MAX(id) AS id, COUNT(*) AS n FROM whatsapp_chat_messages WHERE organization_id = ?', [$orgId]);
        $s = $this->db->value("SELECT MAX(updated_at) FROM whatsapp_chat_messages WHERE organization_id = ? AND direction = 'out'", [$orgId]);
        return ($r['id'] ?? 0) . '-' . ($r['n'] ?? 0) . '-' . ($s ?? '');
    }

    /** ¿Sigue abierta la ventana de 24 horas para responder con texto libre? */
    public static function windowOpen(?string $lastInboundUtc): bool
    {
        return $lastInboundUtc !== null && strtotime($lastInboundUtc . ' UTC') > time() - self::WINDOW_HOURS * 3600;
    }

    /** Envía una respuesta de texto. Lanza DomainException con un mensaje claro si no se puede. */
    public function reply(int $orgId, int $chatId, int $userId, string $text): array
    {
        $chat = $this->chat($orgId, $chatId) ?? throw new \DomainException('La conversación no existe.');
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($text === '') {
            throw new \DomainException('Escribe la respuesta.');
        }
        if (mb_strlen($text) > self::MAX_TEXT) {
            throw new \DomainException('La respuesta es demasiado larga (máximo 4096 caracteres).');
        }
        if (!self::windowOpen($chat['last_inbound_at'])) {
            throw new \DomainException('Pasaron más de 24 horas desde el último mensaje de esta persona. WhatsApp solo permite volver a escribirle con una plantilla aprobada; '
                . 'puedes enviarle un aviso desde «Avisos WhatsApp» o esperar a que te escriba.');
        }
        $cfg = $this->integrations->get($orgId, 'whatsapp');
        if (empty($cfg['enabled']) || empty($cfg['secrets']['access_token']) || empty($cfg['settings']['phone_number_id'])) {
            throw new \DomainException('WhatsApp no está activo. Revísalo en Configuración › Integraciones.');
        }
        $res = $this->wa->sendText((string) $cfg['secrets']['access_token'], (string) $cfg['settings']['phone_number_id'], (string) $chat['wa_id'], $text);
        $now = Database::now();
        $this->db->insert('whatsapp_chat_messages', ['organization_id' => $orgId, 'chat_id' => $chatId, 'direction' => 'out', 'type' => 'text', 'body' => $text,
            'provider_message_id' => $res['ok'] ? $res['id'] : null, 'status' => $res['ok'] ? 'sent' : 'failed', 'error' => $res['ok'] ? null : mb_substr((string) $res['error'], 0, 500),
            'user_id' => $userId, 'created_at' => $now, 'updated_at' => $now]);
        $this->db->update('whatsapp_chats', ['last_message_at' => $now, 'last_preview' => mb_substr($text, 0, 200), 'unread' => 0, 'updated_at' => $now],
            ['id' => $chatId, 'organization_id' => $orgId]);
        return $res;
    }
}
