<?php
declare(strict_types=1);

namespace App\Domain\Members;

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\Messaging\MessageService;
use App\Domain\Tenancy\TenantDb;

/**
 * Pre-registro en línea. La liga pública es de la empresa (no de una persona) y se puede desactivar o cambiar.
 * Cada solicitud queda en revisión; al aprobarla se crea el socio con las reglas normales (duplicados incluidos).
 */
final class SignupService
{
    public const HOW_FOUND = ['recomendacion' => 'Recomendación de un amigo', 'redes' => 'Redes sociales', 'pase' => 'Pasé por el gimnasio',
        'google' => 'Google o mapas', 'otro' => 'Otro'];

    public const RULES = [
        'first_name' => 'required|max:100', 'last_name' => 'required|max:150', 'birth_date' => 'nullable|date',
        'phone' => 'required|phone', 'whatsapp' => 'nullable|phone', 'email' => 'nullable|email', 'address' => 'nullable|max:255',
        'emergency_name' => 'nullable|max:150', 'emergency_phone' => 'nullable|phone', 'health_notes' => 'nullable|max:1000',
        'how_found' => 'nullable|in:recomendacion,redes,pase,google,otro', 'membership_plan_id' => 'nullable|int', 'branch_id' => 'nullable|int',
        'whatsapp_opt_in' => 'nullable|in:1', 'privacy' => 'required|in:1',
        'id_doc_type' => 'nullable|in:ine,estudiante,otra', 'curp' => 'nullable|max:18', 'ocr_fields' => 'nullable|max:2000',
        'has_injury' => 'required|in:0,1', 'injury_notes' => 'nullable|max:500', 'join_reasons' => 'nullable|array',
    ];

    /** Razones por las que se inscribe (se puede elegir más de una). */
    public const JOIN_REASONS = ['estilo_vida' => 'Cambiar mi estilo de vida', 'bajar_peso' => 'Bajar de peso', 'masa_muscular' => 'Ganar masa muscular',
        'prescripcion' => 'Por prescripción médica', 'invitacion' => 'Invitación de un amigo o familiar'];

    public const DOC_TYPES = ['ine' => 'INE', 'estudiante' => 'Credencial de estudiante', 'otra' => 'Otra identificación'];
    private const IMAGES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(private Database $db, private TenantDb $t, private MemberService $members)
    {
    }

    // ---------- Liga pública ----------

    /** Empresa con el pre-registro activo para esa liga, o null. */
    public function orgForKey(string $key): ?array
    {
        return $this->db->one("SELECT * FROM organizations WHERE signup_key = ? AND signup_enabled = 1 AND status <> 'cancelled'", [$key]);
    }

    public function branches(int $orgId): array
    {
        return $this->db->all('SELECT id, name FROM branches WHERE organization_id = ? ORDER BY id', [$orgId]);
    }

    public function plans(int $orgId): array
    {
        return $this->db->all("SELECT id, name, price FROM membership_plans WHERE organization_id = ? AND status = 'active' ORDER BY price, name", [$orgId]);
    }

    /** Guarda la solicitud. Si la misma persona (teléfono) ya tiene una pendiente, la actualiza en lugar de duplicarla. */
    public function submit(array $org, array $d, string $ip, string $ua, array $files = []): int
    {
        $orgId = (int) $org['id'];
        $curp = mb_strtoupper(preg_replace('/\s+/', '', (string) ($d['curp'] ?? '')));
        if ($curp !== '' && !preg_match('/^[A-Z][AEIOUX][A-Z]{2}\d{6}[HMX][A-Z]{5}[0-9A-Z]\d$/', $curp)) {
            throw new \App\Core\ValidationException(['curp' => 'La CURP no tiene un formato válido (18 caracteres).'], $d);
        }
        // Archivos: se validan antes de guardar nada; un error regresa al formulario con lo que ya escribió.
        $stored = [];
        $fields = ['photo' => 'signup-photos'] + (!empty($org['signup_id_scan']) ? ['id_doc' => 'signup-ids'] : []);
        if ((string) ($d['has_injury'] ?? '') === '1' && trim((string) ($d['injury_notes'] ?? '')) === '') {
            throw new \App\Core\ValidationException(['injury_notes' => 'Cuéntanos qué lesión o secuela tienes.'], $d);
        }
        $reasons = array_values(array_intersect((array) ($d['join_reasons'] ?? []), array_keys(self::JOIN_REASONS)));
        foreach ($fields as $field => $folder) {
            $f = $files[$field] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            try {
                $stored[$field] = $this->members->storeUpload($f, self::IMAGES, 8192, $folder, $orgId)['path'];
            } catch (\DomainException $e) {
                foreach ($stored as $p) {
                    @unlink(app()->basePath . '/storage/app/private/' . $p);
                }
                throw new \App\Core\ValidationException([$field => $e->getMessage() === 'Tipo de archivo no permitido.'
                    ? 'Sube una foto en JPG o PNG.' : $e->getMessage()], $d);
            }
        }
        $ocr = json_decode((string) ($d['ocr_fields'] ?? ''), true);
        $ocr = is_array($ocr) ? array_intersect_key(array_map(fn ($v) => mb_substr((string) $v, 0, 200), $ocr),
            array_flip(['first_name', 'last_name', 'birth_date', 'address', 'curp'])) : [];
        $branches = array_column($this->branches($orgId), 'id');
        $branch = (int) ($d['branch_id'] ?? 0);
        if (!in_array($branch, array_map('intval', $branches), true)) {
            $branch = (int) $branches[0];
        }
        $plan = (int) ($d['membership_plan_id'] ?? 0);
        if ($plan && !in_array($plan, array_map('intval', array_column($this->plans($orgId), 'id')), true)) {
            $plan = 0;
        }
        $row = [
            'branch_id' => $branch, 'first_name' => self::name($d['first_name']), 'last_name' => self::name($d['last_name']),
            'birth_date' => $d['birth_date'] ?: null, 'phone' => $d['phone'], 'whatsapp' => $d['whatsapp'] ?: $d['phone'],
            'email' => $d['email'] ? mb_strtolower($d['email']) : null, 'address' => $d['address'] ?: null,
            'emergency_name' => $d['emergency_name'] ?: null, 'emergency_phone' => $d['emergency_phone'] ?: null,
            'health_notes' => $d['health_notes'] ?: null, 'how_found' => $d['how_found'] ?: null, 'membership_plan_id' => $plan ?: null,
            'whatsapp_opt_in' => !empty($d['whatsapp_opt_in']) ? 1 : 0, 'privacy_accepted_at' => Database::now(),
            'ip' => mb_substr($ip, 0, 45), 'user_agent' => mb_substr($ua, 0, 255),
            'curp' => $curp ?: null, 'ocr_fields' => $ocr ? json_encode($ocr, JSON_UNESCAPED_UNICODE) : null,
            'has_injury' => (int) $d['has_injury'], 'injury_notes' => (string) $d['has_injury'] === '1' ? mb_substr(trim((string) $d['injury_notes']), 0, 500) : null,
            'join_reasons' => $reasons ? implode(',', $reasons) : null,
        ];
        if (isset($stored['photo'])) {
            $row['photo_path'] = $stored['photo'];
        }
        if (isset($stored['id_doc'])) {
            $row['id_doc_path'] = $stored['id_doc'];
            $row['id_doc_type'] = $d['id_doc_type'] ?: 'otra';
        }
        $existing = $this->db->value("SELECT id FROM member_signups WHERE organization_id = ? AND status = 'pending' AND phone = ?", [$orgId, $row['phone']]);
        if ($existing) {
            $old = $this->db->one('SELECT photo_path, id_doc_path FROM member_signups WHERE id = ?', [$existing]);
            foreach (['photo_path', 'id_doc_path'] as $c) {
                if (isset($row[$c]) && $old[$c]) {
                    @unlink(app()->basePath . '/storage/app/private/' . $old[$c]);
                }
            }
            $this->db->update('member_signups', $row, ['id' => $existing]);
            return (int) $existing;
        }
        return $this->db->insert('member_signups', $row + ['organization_id' => $orgId, 'status' => 'pending', 'created_at' => Database::now()]);
    }

    // ---------- Revisión (personal del gimnasio) ----------

    public function pendingCount(): int
    {
        return (int) $this->t->value("SELECT COUNT(*) FROM member_signups WHERE organization_id = :org AND status = 'pending'");
    }

    public function list(string $status): array
    {
        return $this->t->all("SELECT s.*, b.name AS branch_name, p.name AS plan_name, CONCAT(u.name) AS reviewer
            FROM member_signups s JOIN branches b ON b.id = s.branch_id
            LEFT JOIN membership_plans p ON p.id = s.membership_plan_id LEFT JOIN users u ON u.id = s.reviewed_by
            WHERE s.organization_id = :org AND s.status = :st ORDER BY " . ($status === 'pending' ? 's.created_at' : 's.reviewed_at DESC') . ' LIMIT 200',
            ['st' => $status]);
    }

    public function find(int $id): array
    {
        return $this->t->one('SELECT s.*, b.name AS branch_name, p.name AS plan_name FROM member_signups s JOIN branches b ON b.id = s.branch_id
            LEFT JOIN membership_plans p ON p.id = s.membership_plan_id WHERE s.id = :id AND s.organization_id = :org', ['id' => $id])
            ?? throw new HttpException(404);
    }

    /** Posibles socios repetidos (mismas reglas que el alta manual). */
    public function duplicates(array $s): array
    {
        return $this->members->duplicates($s);
    }

    /** Crea el socio con los datos (posiblemente corregidos por el personal) y marca la solicitud como aprobada. */
    public function approve(int $id, array $d, bool $allowDuplicate): int
    {
        $s = $this->find($id);
        if ($s['status'] !== 'pending') {
            throw new \DomainException('Esta solicitud ya fue revisada.');
        }
        $extra = array_filter([
            'Pre-registro en línea del ' . local_date(substr($s['created_at'], 0, 10)) . '.',
            $s['plan_name'] ? 'Plan de interés: ' . $s['plan_name'] . '.' : null,
            $s['join_reasons'] ? 'Razón por la que entró: ' . self::reasonsText($s['join_reasons']) . '.' : null,
            $s['has_injury'] !== null ? 'Lesión o secuela que afecte su movilidad: ' . ($s['has_injury'] ? 'Sí — ' . $s['injury_notes'] : 'No') . '.' : null,
            $s['how_found'] ? 'Nos conoció por: ' . (self::HOW_FOUND[$s['how_found']] ?? $s['how_found']) . '.' : null,
            $s['health_notes'] ? 'Salud / lesiones (dicho por el socio): ' . $s['health_notes'] : null,
            $s['curp'] ? 'CURP: ' . $s['curp'] : null,
        ]);
        $d['notes'] = trim(($d['notes'] ?? '') . "\n" . implode("\n", $extra));
        $memberId = $this->members->create($d, $allowDuplicate);
        // La foto pasa a ser la del socio y la identificación queda en su expediente (Documentos).
        if ($s['photo_path'] && is_file(self::abs($s['photo_path']))) {
            $this->t->update('members', ['photo_path' => $s['photo_path']], ['id' => $memberId]);
        }
        if ($s['id_doc_path'] && is_file($abs = self::abs($s['id_doc_path']))) {
            $this->t->insert('member_documents', ['member_id' => $memberId, 'path' => $s['id_doc_path'],
                'original_name' => (self::DOC_TYPES[$s['id_doc_type']] ?? 'Identificación') . ' (pre-registro).' . pathinfo($abs, PATHINFO_EXTENSION),
                'mime' => (new \finfo(FILEINFO_MIME_TYPE))->file($abs), 'size' => (int) filesize($abs), 'uploaded_by' => auth()->id(), 'created_at' => Database::now()]);
        }
        $this->t->update('member_signups', ['status' => 'approved', 'member_id' => $memberId, 'reviewed_by' => auth()->id(), 'reviewed_at' => Database::now()], ['id' => $id]);
        if ((int) $s['whatsapp_opt_in']) {
            $msg = app()->make(MessageService::class);
            $msg->setConsent(tenant()->id(), $memberId, true, 'pre-registro');
            $msg->onWelcome(tenant()->id(), $memberId);
        }
        app()->audit()->log('member_signup.approved', 'member_signup', $id, null, ['member_id' => $memberId]);
        return $memberId;
    }

    public function reject(int $id, string $reason): void
    {
        $s = $this->find($id);
        if ($s['status'] !== 'pending') {
            throw new \DomainException('Esta solicitud ya fue revisada.');
        }
        // Rechazada: la foto y la identificación se borran; no hay motivo para conservarlas.
        foreach (['photo_path', 'id_doc_path'] as $c) {
            if ($s[$c]) {
                @unlink(self::abs($s[$c]));
            }
        }
        $this->t->update('member_signups', ['status' => 'rejected', 'reject_reason' => mb_substr($reason, 0, 255), 'reviewed_by' => auth()->id(),
            'reviewed_at' => Database::now(), 'photo_path' => null, 'id_doc_path' => null], ['id' => $id]);
        app()->audit()->log('member_signup.rejected', 'member_signup', $id, null, ['reason' => $reason]);
    }

    /** Borra la solicitud por completo (cualquier estado) junto con su foto e identificación. El socio aprobado no se toca. */
    public function delete(int $id): array
    {
        $s = $this->find($id);
        foreach (['photo_path', 'id_doc_path'] as $c) {
            if ($s[$c]) {
                @unlink(self::abs($s[$c]));
            }
        }
        $this->t->query('DELETE FROM member_signups WHERE id = :id AND organization_id = :org', ['id' => $id]);
        app()->audit()->log('member_signup.deleted', 'member_signup', $id, ['name' => $s['first_name'] . ' ' . $s['last_name'], 'phone' => $s['phone'],
            'status' => $s['status'], 'member_id' => $s['member_id']], null);
        return $s;
    }

    public static function reasonsText(?string $csv): string
    {
        return implode(', ', array_map(fn ($k) => self::JOIN_REASONS[$k] ?? $k, array_filter(explode(',', (string) $csv))));
    }

    // ---------- Configuración de la liga ----------

    /** @return array{enabled:bool, key:?string, id_scan:bool} */
    public function settings(): array
    {
        $o = $this->db->one('SELECT signup_enabled, signup_key, signup_id_scan FROM organizations WHERE id = ?', [tenant()->id()]);
        return ['enabled' => (bool) $o['signup_enabled'], 'key' => $o['signup_key'], 'id_scan' => (bool) $o['signup_id_scan']];
    }

    public function configure(bool $enabled, bool $newLink, ?bool $idScan = null): array
    {
        $cur = $this->settings();
        $key = $cur['key'];
        if (!$key || $newLink) {
            $key = bin2hex(random_bytes(16));
        }
        $idScan ??= $cur['id_scan'];
        $this->db->update('organizations', ['signup_enabled' => $enabled ? 1 : 0, 'signup_key' => $key, 'signup_id_scan' => $idScan ? 1 : 0], ['id' => tenant()->id()]);
        app()->audit()->log('member_signup.link_configured', 'organization', tenant()->id(), $cur, ['enabled' => $enabled, 'new_link' => $newLink, 'id_scan' => $idScan]);
        return ['enabled' => $enabled, 'key' => $key, 'id_scan' => $idScan];
    }

    /** Ruta del archivo de una solicitud ('photo' o 'id'), solo para el personal. */
    public function file(int $id, string $kind): ?string
    {
        $s = $this->find($id);
        $p = $kind === 'photo' ? $s['photo_path'] : $s['id_doc_path'];
        return $p && is_file(self::abs($p)) ? self::abs($p) : null;
    }

    private static function abs(string $rel): string
    {
        return app()->basePath . '/storage/app/private/' . $rel;
    }

    private static function name(string $s): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', $s));
        return $s === mb_strtolower($s) || $s === mb_strtoupper($s) ? mb_convert_case($s, MB_CASE_TITLE, 'UTF-8') : $s;
    }
}
