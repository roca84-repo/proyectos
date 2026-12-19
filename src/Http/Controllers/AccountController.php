<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Totp;
use App\Domain\Identity\AccountService;

/** Mi cuenta: contraseña, verificación en dos pasos y dispositivos. */
final class AccountController extends Controller
{
    private function acc(): AccountService
    {
        return $this->service(AccountService::class);
    }

    public function show(Request $r): Response
    {
        $u = auth()->user();
        return view('account/show', [
            'user' => $u,
            'sessions' => $this->acc()->sessions((int) $u['id']),
            'currentSession' => session()->id(),
            'mfaRequired' => auth()->mfaRequired($u),
        ]);
    }

    public function password(Request $r): Response
    {
        $d = $this->validate($r, ['current_password' => 'required', 'password' => 'required|password|confirmed']);
        if (!$this->acc()->changePassword(auth()->user(), $d['current_password'], $d['password'])) {
            session()->flash('errors', ['current_password' => 'La contraseña actual no es correcta.']);
            return redirect('/account');
        }
        flash('success', 'Contraseña actualizada. Se cerraron tus otras sesiones.');
        return redirect('/account');
    }

    public function mfa(Request $r): Response
    {
        $u = auth()->user();
        $codes = session()->getFlash('recovery_codes');
        if ($u['mfa_enabled_at']) {
            return view('account/mfa', ['user' => $u, 'enabled' => true, 'codes' => $codes, 'required' => auth()->mfaRequired($u)]);
        }
        $secret = session()->get('mfa.setup_secret') ?: $this->acc()->startMfaSetup();
        return view('account/mfa', [
            'user' => $u, 'enabled' => false, 'secret' => $secret, 'codes' => null,
            'uri' => Totp::uri($secret, $u['email'], (string) app()->config('security.mfa_issuer')),
            'required' => auth()->mfaRequired($u),
        ]);
    }

    public function confirmMfa(Request $r): Response
    {
        $d = $this->validate($r, ['code' => 'required|regex:/^\d{6}$/']);
        $codes = $this->acc()->confirmMfa(auth()->user(), $d['code']);
        if ($codes === null) {
            session()->flash('errors', ['code' => 'El código no coincide. Revisa la hora de tu teléfono e intenta de nuevo.']);
            return redirect('/account/mfa');
        }
        session()->flash('recovery_codes', $codes);
        flash('success', 'Verificación en dos pasos activada. Guarda tus códigos de recuperación.');
        return redirect('/account/mfa');
    }

    public function disableMfa(Request $r): Response
    {
        $u = auth()->user();
        $d = $this->validate($r, ['current_password' => 'required']);
        if (!password_verify($d['current_password'], $u['password'])) {
            session()->flash('errors', ['current_password' => 'Contraseña incorrecta.']);
            return redirect('/account/mfa');
        }
        if (auth()->mfaRequired($u)) {
            flash('error', 'Tu rol exige verificación en dos pasos; no se puede desactivar.');
            return redirect('/account/mfa');
        }
        $this->acc()->disableMfa($u);
        flash('success', 'Verificación en dos pasos desactivada.');
        return redirect('/account/mfa');
    }

    public function revokeSession(Request $r): Response
    {
        $d = $this->validate($r, ['session' => 'required|regex:/^[a-f0-9]{64}$/']);
        if ($d['session'] === session()->id()) {
            flash('error', 'Para cerrar esta sesión usa «Cerrar sesión».');
        } elseif ($this->acc()->revokeSession(auth()->id(), $d['session'])) {
            flash('success', 'Sesión cerrada en ese dispositivo.');
        }
        return redirect('/account');
    }

    public function revokeOthers(Request $r): Response
    {
        $n = $this->acc()->revokeAll(auth()->id(), session()->id());
        flash('success', "Se cerraron $n sesión(es) en otros dispositivos.");
        return redirect('/account');
    }
}
