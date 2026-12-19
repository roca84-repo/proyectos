<?php
declare(strict_types=1);

namespace App\Domain\Saas;

use App\Core\Database;
use App\Core\HttpException;

/** Tickets e incidencias entre gimnasios y el equipo SaaS. */
final class SupportService
{
    public function __construct(private Database $db)
    {
    }

    public function open(int $orgId, int $userId, array $d): int
    {
        return $this->db->transaction(function () use ($orgId, $userId, $d) {
            $id = $this->db->insert('support_tickets', [
                'organization_id' => $orgId, 'type' => $d['type'], 'subject' => $d['subject'],
                'priority' => $d['priority'], 'status' => 'abierto', 'created_by' => $userId,
                'created_at' => Database::now(), 'updated_at' => Database::now(),
            ]);
            $this->db->update('support_tickets', ['folio' => sprintf('TCK-%06d', $id)], ['id' => $id]);
            $this->db->insert('support_ticket_messages', ['support_ticket_id' => $id, 'user_id' => $userId,
                'body' => $d['body'], 'is_internal' => 0, 'created_at' => Database::now()]);
            app()->audit()->log('support.ticket_opened', 'support_ticket', $id, null, ['subject' => $d['subject'], 'priority' => $d['priority']], organizationId: $orgId);
            return $id;
        });
    }

    /** $orgId = null solo para el panel SaaS. */
    public function list(?int $orgId, array $f = []): array
    {
        $sql = 'SELECT t.*, o.name AS organization_name, c.name AS creator_name, a.name AS assignee_name
                FROM support_tickets t JOIN organizations o ON o.id = t.organization_id
                JOIN users c ON c.id = t.created_by LEFT JOIN users a ON a.id = t.assigned_to WHERE 1=1';
        $p = [];
        if ($orgId !== null) {
            $sql .= ' AND t.organization_id = :org';
            $p['org'] = $orgId;
        }
        foreach (['status', 'priority', 'type'] as $k) {
            if (!empty($f[$k])) {
                $sql .= " AND t.$k = :$k";
                $p[$k] = $f[$k];
            }
        }
        return $this->db->all($sql . " ORDER BY FIELD(t.status,'abierto','en_proceso','esperando_cliente','resuelto','cerrado'), FIELD(t.priority,'critica','alta','media','baja'), t.id DESC", $p);
    }

    public function find(int $id, ?int $orgId): array
    {
        $t = $this->db->one('SELECT t.*, o.name AS organization_name FROM support_tickets t JOIN organizations o ON o.id = t.organization_id WHERE t.id = ?', [$id]);
        if (!$t || ($orgId !== null && (int) $t['organization_id'] !== $orgId)) {
            throw new HttpException(404);
        }
        $t['messages'] = $this->db->all(
            'SELECT m.*, u.name AS user_name, u.is_superadmin FROM support_ticket_messages m JOIN users u ON u.id = m.user_id
             WHERE m.support_ticket_id = ?' . ($orgId !== null ? ' AND m.is_internal = 0' : '') . ' ORDER BY m.id', [$id]);
        return $t;
    }

    public function reply(int $id, ?int $orgId, int $userId, string $body, bool $internal = false): void
    {
        $t = $this->find($id, $orgId);
        if ($t['status'] === 'cerrado') {
            throw new \DomainException('El ticket está cerrado.');
        }
        $this->db->insert('support_ticket_messages', ['support_ticket_id' => $id, 'user_id' => $userId, 'body' => $body,
            'is_internal' => $orgId === null && $internal ? 1 : 0, 'created_at' => Database::now()]);
        $newStatus = $orgId !== null && $t['status'] === 'esperando_cliente' ? 'en_proceso' : $t['status'];
        $this->db->update('support_tickets', ['status' => $newStatus, 'updated_at' => Database::now()], ['id' => $id]);
    }

    public function manage(int $id, array $d): void
    {
        $t = $this->find($id, null);
        $row = ['status' => $d['status'], 'priority' => $d['priority'], 'assigned_to' => $d['assigned_to'] ?: null, 'updated_at' => Database::now()];
        if ($row['assigned_to'] && !$this->db->value('SELECT 1 FROM users WHERE id = ? AND is_superadmin = 1', [$row['assigned_to']])) {
            throw new HttpException(422, 'Responsable inválido.');
        }
        $row['closed_at'] = in_array($d['status'], ['resuelto', 'cerrado'], true) ? ($t['closed_at'] ?? Database::now()) : null;
        $this->db->update('support_tickets', $row, ['id' => $id]);
        app()->audit()->log('support.ticket_updated', 'support_ticket', $id,
            array_intersect_key($t, $row), $row, organizationId: (int) $t['organization_id'], origin: 'saas');
    }
}
