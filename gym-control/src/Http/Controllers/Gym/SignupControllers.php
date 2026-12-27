<?php
declare(strict_types=1);

namespace App\Http\Controllers\Gym;

use App\Core\Request;
use App\Core\Response;
use App\Domain\Members\DuplicateMember;
use App\Domain\Members\MemberService;
use App\Domain\Members\SignupService;

/** Bandeja de pre-registros: revisar, corregir, aprobar (crea el socio) o rechazar. */
final class SignupAdminController extends GymController
{
    private function svc(): SignupService
    {
        return $this->service(SignupService::class);
    }

    public function index(Request $r): Response
    {
        $tab = in_array($r->input('estado'), ['approved', 'rejected'], true) ? $r->input('estado') : 'pending';
        return view('gym/signups/index', ['rows' => $this->svc()->list($tab), 'tab' => $tab, 'pending' => $this->svc()->pendingCount(),
            'link' => $this->svc()->settings()]);
    }

    public function show(Request $r, int $id): Response
    {
        $s = $this->svc()->find($id);
        return view('gym/signups/show', ['s' => $s, 'duplicates' => $s['status'] === 'pending' ? $this->svc()->duplicates($s) : [],
            'branches' => $this->allowedBranches()]);
    }

    public function approve(Request $r, int $id): Response
    {
        $d = $this->validate($r, MemberService::RULES + ['branch_id' => 'required|int']);
        $d['branch_id'] = (int) $d['branch_id'];
        try {
            $memberId = $this->svc()->approve($id, $d, $r->input('allow_duplicate') === '1');
        } catch (DuplicateMember $e) {
            flash('warning', $e->getMessage() . ' Si de verdad es otra persona, marca «Es otra persona» y vuelve a aprobar.');
            return redirect("/app/signups/$id");
        }
        flash('success', 'Socio dado de alta. Ahora puedes venderle una membresía.');
        return redirect("/app/members/$memberId");
    }

    public function reject(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['reason' => 'required|max:255']);
        $this->svc()->reject($id, $d['reason']);
        flash('success', 'Solicitud rechazada.');
        return redirect('/app/signups');
    }

    public function delete(Request $r, int $id): Response
    {
        $s = $this->svc()->delete($id);
        flash('success', 'Pre-registro de ' . $s['first_name'] . ' ' . $s['last_name'] . ' eliminado.');
        return redirect('/app/signups' . ($s['status'] === 'pending' ? '' : '?estado=' . $s['status']));
    }

    /** Foto o identificación de la solicitud (solo personal con permiso de alta). */
    public function file(Request $r, int $id): Response
    {
        $path = $this->svc()->file($id, $r->input('tipo') === 'foto' ? 'photo' : 'id') ?? throw new \App\Core\HttpException(404);
        return new Response((string) file_get_contents($path), 200, ['Content-Type' => (new \finfo(FILEINFO_MIME_TYPE))->file($path),
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function settings(Request $r): Response
    {
        $d = $this->validate($r, ['enabled' => 'nullable|in:1', 'new_link' => 'nullable|in:1', 'id_scan' => 'nullable|in:1']);
        $this->svc()->configure(!empty($d['enabled']), !empty($d['new_link']), !empty($d['id_scan']));
        flash('success', !empty($d['new_link']) ? 'Liga nueva generada: la anterior ya no funciona.' : (!empty($d['enabled']) ? 'Pre-registro en línea activado.' : 'Pre-registro en línea desactivado.'));
        return redirect('/app/signups');
    }
}
