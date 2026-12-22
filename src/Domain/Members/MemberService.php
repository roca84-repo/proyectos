<?php
declare(strict_types=1);

namespace App\Domain\Members;

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\Tenancy\Sequence;
use App\Domain\Tenancy\TenantDb;

/** Expediente de socios: alta, duplicados, estado, notas, documentos, importación y exportación. */
final class MemberService
{
    public const MANUAL_STATUSES = ['suspended', 'inactive', 'dropped'];

    public function __construct(private Database $db, private TenantDb $t, private Sequence $seq)
    {
    }

    // ---------- Consulta ----------

    public function search(array $f, int $page = 1, int $per = 25): array
    {
        $where = ['m.organization_id = :org'];
        $p = [];
        if (!empty($f['q'])) {
            $q = trim((string) $f['q']);
            if (ctype_digit($q)) {
                $where[] = '(m.member_number = :num OR m.phone LIKE :qlike OR m.whatsapp LIKE :qlike2)';
                $p['num'] = (int) $q;
                $p['qlike'] = $p['qlike2'] = '%' . $q . '%';
            } else {
                $where[] = "(CONCAT(m.first_name, ' ', m.last_name) LIKE :q OR m.email LIKE :q2)";
                $p['q'] = $p['q2'] = '%' . $q . '%';
            }
        }
        if (!empty($f['status'])) {
            $where[] = 'm.status = :st';
            $p['st'] = $f['status'];
        }
        if (!empty($f['branch_id'])) {
            $where[] = 'm.branch_id = :bid';
            $p['bid'] = (int) $f['branch_id'];
        }
        if (!empty($f['debt'])) {
            $where[] = "EXISTS (SELECT 1 FROM receivables r WHERE r.member_id = m.id AND r.status IN ('pending','partial'))";
        }
        // Semáforo de vigencia: última vigencia (activa, congelada o vencida) y si hay una membresía congelada.
        $today = today_local();
        $soon = (new \DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d');
        $vexp = "(SELECT MAX(x.ends_on) FROM member_memberships x WHERE x.member_id = m.id AND x.status IN ('active','frozen','expired'))";
        $fexp = "EXISTS (SELECT 1 FROM member_memberships x WHERE x.member_id = m.id AND x.status = 'frozen')";
        $manual = "m.status IN ('suspended','inactive','dropped')";
        // Fechas generadas por el servidor (Y-m-d): van literales porque se repiten en la consulta.
        [$qt, $qs] = ["'" . preg_replace('/[^0-9-]/', '', $today) . "'", "'" . preg_replace('/[^0-9-]/', '', $soon) . "'"];
        $conds = [
            'vigentes' => "NOT $manual AND ($fexp OR $vexp > $qs)",
            'por_vencer' => "NOT $manual AND NOT $fexp AND $vexp BETWEEN $qt AND $qs",
            'vencidos' => "NOT $manual AND NOT $fexp AND $vexp < $qt",
            'sin' => "NOT $manual AND $vexp IS NULL",
        ];
        $base = implode(' AND ', $where);
        $pd = $p;
        $counts = $this->t->one('SELECT COUNT(*) AS todos, ' . implode(', ', array_map(fn ($k, $c) => "COALESCE(SUM($c), 0) AS $k", array_keys($conds), $conds))
            . " FROM members m WHERE $base", $pd);
        $vig = $f['vig'] ?? '';
        if (!empty($f['expiring'])) {
            $vig = 'por_vencer';
        }
        $where2 = $where;
        $p2 = $p;
        if (isset($conds[$vig])) {
            $where2[] = $conds[$vig];
            $p2 = $pd;
        }
        $sqlWhere = implode(' AND ', $where2);
        $total = (int) $this->t->value("SELECT COUNT(*) FROM members m WHERE $sqlWhere", $p2);
        $order = match ($f['sort'] ?? '') {
            'vence' => 'ends_on IS NULL, ends_on, m.first_name, m.last_name',
            'cumple' => "m.birth_date IS NULL, DATE_FORMAT(m.birth_date, '%m%d') < :mmdd, DATE_FORMAT(m.birth_date, '%m%d'), m.first_name, m.last_name",
            default => 'm.first_name, m.last_name',
        };
        $pq = $p2;
        if (($f['sort'] ?? '') === 'cumple') {
            $pq['mmdd'] = substr(str_replace('-', '', $today), 4);
        }
        $rows = $this->t->all(
            "SELECT m.*, b.name AS branch_name, $vexp AS ends_on, $fexp AS frozen,
               (SELECT COALESCE(SUM(r.balance), 0) FROM receivables r WHERE r.member_id = m.id AND r.status IN ('pending','partial')) AS balance
             FROM members m JOIN branches b ON b.id = m.branch_id
             WHERE $sqlWhere ORDER BY $order LIMIT " . (int) $per . ' OFFSET ' . (int) (($page - 1) * $per), $pq);
        $withBirth = (int) $this->t->value('SELECT COUNT(*) FROM members m WHERE m.organization_id = :org AND m.birth_date IS NOT NULL');
        return ['rows' => $rows, 'total' => $total, 'counts' => array_map('intval', $counts ?? []), 'with_birth' => $withBirth];
    }

    public function find(int $id): array
    {
        return $this->t->one('SELECT m.*, b.name AS branch_name FROM members m JOIN branches b ON b.id = m.branch_id
            WHERE m.id = :id AND m.organization_id = :org', ['id' => $id]) ?? throw new HttpException(404);
    }

    // ---------- Duplicados ----------

    /** Reglas configurables en settings.duplicate_rules: phone, email, name_birth. */
    public function duplicates(array $d, ?int $ignoreId = null): array
    {
        $settings = json_decode((string) (tenant()->organization()['settings'] ?? '{}'), true) ?: [];
        $rules = $settings['duplicate_rules'] ?? ['phone', 'email', 'name_birth'];
        $cond = [];
        $p = ['ignore' => $ignoreId ?? 0];
        if (in_array('phone', $rules, true) && !empty($d['phone'])) {
            $cond[] = 'm.phone = :phone OR m.whatsapp = :phone2';
            $p['phone'] = $p['phone2'] = $d['phone'];
        }
        if (in_array('email', $rules, true) && !empty($d['email'])) {
            $cond[] = 'm.email = :email';
            $p['email'] = $d['email'];
        }
        if (in_array('name_birth', $rules, true) && !empty($d['birth_date'])) {
            $cond[] = '(m.first_name = :fn AND m.last_name = :ln AND m.birth_date = :bd)';
            $p += ['fn' => $d['first_name'], 'ln' => $d['last_name'], 'bd' => $d['birth_date']];
        }
        if (!$cond) {
            return [];
        }
        return $this->t->all('SELECT m.id, m.member_number, m.first_name, m.last_name, m.phone, m.email FROM members m
            WHERE m.organization_id = :org AND m.id <> :ignore AND (' . implode(' OR ', $cond) . ') LIMIT 5', $p);
    }

    // ---------- Alta y edición ----------

    public function create(array $d, bool $allowDuplicate = false): int
    {
        tenant()->assertBranch((int) $d['branch_id']);
        $dups = $this->duplicates($d);
        if ($dups && !$allowDuplicate) {
            throw new DuplicateMember($dups);
        }
        return $this->db->transaction(function () use ($d, $dups) {
            $id = $this->t->insert('members', $this->row($d) + [
                'member_number' => $this->seq->next(tenant()->id(), 'member'),
                'status' => 'prospect', 'registered_on' => today_local(), 'created_by' => auth()->id(),
                'created_at' => Database::now(),
            ]);
            app()->audit()->log('member.created', 'member', $id, null, $this->row($d) + ($dups ? ['duplicado_confirmado' => array_column($dups, 'id')] : []));
            return $id;
        });
    }

    public function update(int $id, array $d, bool $allowDuplicate = false): void
    {
        $old = $this->find($id);
        tenant()->assertBranch((int) $d['branch_id']);
        $dups = $this->duplicates($d, $id);
        if ($dups && !$allowDuplicate) {
            throw new DuplicateMember($dups);
        }
        $row = $this->row($d);
        $this->t->update('members', $row, ['id' => $id]);
        app()->audit()->log('member.updated', 'member', $id, array_intersect_key($old, $row), $row);
    }

    private function row(array $d): array
    {
        return [
            'branch_id' => (int) $d['branch_id'], 'first_name' => $d['first_name'], 'last_name' => $d['last_name'],
            'birth_date' => $d['birth_date'] ?? null, 'phone' => $d['phone'] ?? null, 'whatsapp' => $d['whatsapp'] ?? null,
            'email' => $d['email'] ?? null, 'address' => $d['address'] ?? null, 'emergency_name' => $d['emergency_name'] ?? null,
            'emergency_phone' => $d['emergency_phone'] ?? null, 'notes' => $d['notes'] ?? null, 'updated_at' => Database::now(),
        ];
    }

    /** Estados manuales: suspendido, inactivo, baja. "Reactivar" regresa al estado calculado. */
    public function setManualStatus(int $id, ?string $status, string $reason): void
    {
        $m = $this->find($id);
        if ($status !== null && !in_array($status, self::MANUAL_STATUSES, true)) {
            throw new HttpException(422, 'Estado inválido.');
        }
        if ($status === null) {
            $this->t->update('members', ['status' => 'prospect', 'updated_at' => Database::now()], ['id' => $id]);
            $this->recomputeStatus($id, true);
        } else {
            $this->t->update('members', ['status' => $status, 'updated_at' => Database::now()], ['id' => $id]);
        }
        $new = $this->find($id)['status'];
        app()->audit()->log('member.status_changed', 'member', $id, ['status' => $m['status']], ['status' => $new, 'reason' => $reason]);
    }

    /**
     * Estado calculado a partir de las membresías. Los estados manuales se respetan
     * salvo que $force sea verdadero (reactivación).
     */
    public function recomputeStatus(int $memberId, bool $force = false): string
    {
        $m = $this->db->one('SELECT status, organization_id FROM members WHERE id = ?', [$memberId]);
        if (!$force && in_array($m['status'], self::MANUAL_STATUSES, true)) {
            return $m['status'];
        }
        $today = today_local();
        $live = (int) $this->db->value("SELECT COUNT(*) FROM member_memberships WHERE member_id = ? AND status IN ('active','frozen')
            AND (ends_on IS NULL OR ends_on >= ?)", [$memberId, $today]);
        $any = (int) $this->db->value('SELECT COUNT(*) FROM member_memberships WHERE member_id = ?', [$memberId]);
        $status = $live ? 'active' : ($any ? 'expired' : 'prospect');
        if ($status !== $m['status']) {
            $this->db->update('members', ['status' => $status, 'updated_at' => Database::now()], ['id' => $memberId]);
        }
        return $status;
    }

    // ---------- Notas, foto y documentos ----------

    public function addNote(int $memberId, string $body): void
    {
        $this->find($memberId);
        $this->t->insert('member_notes', ['member_id' => $memberId, 'user_id' => auth()->id(), 'body' => $body, 'created_at' => Database::now()]);
    }

    /** Guarda un archivo subido validando el tipo real. @return array{path:string,mime:string,size:int} */
    public function storeUpload(array $file, array $allowedMimes, int $maxKb, string $folder, ?int $orgId = null): array
    {
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || (!is_uploaded_file($file['tmp_name']) && !app()->config('testing'))) {
            throw new \DomainException('Selecciona un archivo.');
        }
        if ($file['size'] > $maxKb * 1024) {
            throw new \DomainException("El archivo no puede pesar más de $maxKb KB.");
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!isset($allowedMimes[$mime])) {
            throw new \DomainException('Tipo de archivo no permitido.');
        }
        if (str_starts_with($mime, 'image/') && @getimagesize($file['tmp_name']) === false) {
            throw new \DomainException('La imagen está dañada.');
        }
        $rel = $folder . '/' . ($orgId ?? tenant()->id()) . '/' . bin2hex(random_bytes(12)) . '.' . $allowedMimes[$mime];
        $abs = app()->basePath . '/storage/app/private/' . $rel;
        @mkdir(dirname($abs), 0750, true);
        $ok = app()->config('testing') ? copy($file['tmp_name'], $abs) : move_uploaded_file($file['tmp_name'], $abs);
        if (!$ok) {
            throw new \RuntimeException('No se pudo guardar el archivo');
        }
        return ['path' => $rel, 'mime' => $mime, 'size' => (int) $file['size']];
    }

    public function setPhoto(int $memberId, array $file): void
    {
        $this->find($memberId);
        $f = $this->storeUpload($file, ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'], 3072, 'members');
        $this->t->update('members', ['photo_path' => $f['path'], 'updated_at' => Database::now()], ['id' => $memberId]);
        app()->audit()->log('member.photo_updated', 'member', $memberId);
    }

    public function addDocument(int $memberId, array $file): void
    {
        $this->find($memberId);
        $f = $this->storeUpload($file, ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'], 5120, 'member-docs');
        $name = mb_substr(preg_replace('/[^\pL\pN ._-]/u', '', (string) $file['name']) ?: 'documento', 0, 200);
        $this->t->insert('member_documents', ['member_id' => $memberId, 'path' => $f['path'], 'original_name' => $name,
            'mime' => $f['mime'], 'size' => $f['size'], 'uploaded_by' => auth()->id(), 'created_at' => Database::now()]);
        app()->audit()->log('member.document_added', 'member', $memberId, null, ['file' => $name]);
    }

    // ---------- Importación y exportación ----------

    public const IMPORT_COLUMNS = ['nombre', 'apellidos', 'telefono', 'whatsapp', 'correo', 'fecha_nacimiento', 'direccion',
        'contacto_emergencia', 'telefono_emergencia', 'observaciones'];

    /**
     * Importa un CSV (Excel → Guardar como CSV UTF-8). Valida cada fila y omite duplicados.
     * @return array{created:int, skipped:array<int,string>}
     */
    public function import(string $csvPath, int $branchId): array
    {
        tenant()->assertBranch($branchId);
        $fh = fopen($csvPath, 'r');
        $first = (string) fgets($fh);
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);
        $delim = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $header = array_map(fn ($h) => $this->normalizeHeader($h), str_getcsv($first, $delim));
        if (!in_array('nombre', $header, true) || !in_array('apellidos', $header, true)) {
            throw new \DomainException('El archivo debe tener al menos las columnas «nombre» y «apellidos». Descarga la plantilla.');
        }
        $validator = app()->make(\App\Core\Validator::class);
        $created = 0;
        $skipped = [];
        $line = 1;
        while (($row = fgetcsv($fh, 0, $delim)) !== false) {
            $line++;
            if (count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            if ($line > 5001) {
                $skipped[$line] = 'Máximo 5,000 filas por archivo.';
                break;
            }
            $r = [];
            foreach ($header as $i => $h) {
                $r[$h] = trim((string) ($row[$i] ?? ''));
            }
            $birth = trim((string) ($r['fecha_nacimiento'] ?? ''));
            if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $birth, $m)) {
                $birth = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            }
            try {
                $d = $validator->validate([
                    'first_name' => $r['nombre'] ?? '', 'last_name' => $r['apellidos'] ?? '', 'phone' => $r['telefono'] ?? '',
                    'whatsapp' => $r['whatsapp'] ?? '', 'email' => $r['correo'] ?? '', 'birth_date' => $birth,
                    'address' => $r['direccion'] ?? '', 'emergency_name' => $r['contacto_emergencia'] ?? '',
                    'emergency_phone' => $r['telefono_emergencia'] ?? '', 'notes' => $r['observaciones'] ?? '',
                ], self::RULES);
                $d['branch_id'] = $branchId;
                $this->create($d);
                $created++;
            } catch (\App\Core\ValidationException $e) {
                $skipped[$line] = implode(' ', array_map(fn ($k, $v) => self::FIELD_LABELS[$k] . ': ' . $v, array_keys($e->errors), $e->errors));
            } catch (DuplicateMember $e) {
                $skipped[$line] = 'Posible duplicado de socio #' . $e->matches[0]['member_number'];
            }
        }
        fclose($fh);
        app()->audit()->log('members.imported', 'member', null, null, ['created' => $created, 'skipped' => count($skipped)]);
        return ['created' => $created, 'skipped' => $skipped];
    }

    private function normalizeHeader(string $h): string
    {
        $h = mb_strtolower(trim($h));
        $h = strtr($h, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', ' ' => '_']);
        return ['correo_electronico' => 'correo', 'email' => 'correo', 'apellido' => 'apellidos', 'nombres' => 'nombre'][$h] ?? $h;
    }

    public const RULES = [
        'first_name' => 'required|max:100', 'last_name' => 'required|max:150', 'birth_date' => 'nullable|date',
        'phone' => 'nullable|phone', 'whatsapp' => 'nullable|phone', 'email' => 'nullable|email', 'address' => 'nullable|max:255',
        'emergency_name' => 'nullable|max:150', 'emergency_phone' => 'nullable|phone', 'notes' => 'nullable|max:2000',
    ];

    public const FIELD_LABELS = [
        'first_name' => 'Nombre', 'last_name' => 'Apellidos', 'birth_date' => 'Fecha de nacimiento', 'phone' => 'Teléfono',
        'whatsapp' => 'WhatsApp', 'email' => 'Correo', 'address' => 'Dirección', 'emergency_name' => 'Contacto de emergencia',
        'emergency_phone' => 'Teléfono de emergencia', 'notes' => 'Observaciones',
    ];
}

final class DuplicateMember extends \DomainException
{
    public function __construct(public readonly array $matches)
    {
        $m = $matches[0];
        parent::__construct(sprintf('Ya existe un socio parecido: #%d %s %s. Revisa antes de registrar otro.', $m['member_number'], $m['first_name'], $m['last_name']));
    }
}
