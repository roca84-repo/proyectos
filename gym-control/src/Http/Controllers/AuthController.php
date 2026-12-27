<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\Identity\AccountService;
use App\Domain\Identity\Auth;

abstract class Controller
{
    protected function validate(Request $r, array $rules): array
    {
        return app()->make(Validator::class)->validate($r->all(), $rules);
    }

    protected function service(string $class): mixed
    {
        return app()->make($class);
    }
}

final class AuthController extends Controller
{
    public function home(Request $r): Response
    {
        if (!auth()->check()) {
            return redirect('/login');
        }
        return redirect(auth()->user()['is_superadmin'] ? '/saas' : '/app');
    }

    public function showLogin(Request $r): Response
    {
        return view('auth/login');
    }

    public function login(Request $r): Response
    {
        $d = $this->validate($r, ['email' => 'required|email', 'password' => 'required|max:200']);
        [$result, $wait] = auth()->attempt($d['email'], (string) $r->body['password'], $r);
        return match ($result) {
            Auth::OK => $this->afterLogin(),
            Auth::MFA => redirect('/mfa/challenge'),
            Auth::THROTTLED => $this->fail($d['email'], 'Demasiados intentos. Espera ' . max(1, (int) ceil($wait / 60)) . ' minuto(s).'),
            Auth::LOCKED => $this->fail($d['email'], 'La cuenta está bloqueada temporalmente por intentos fallidos. Intenta en ' . max(1, (int) ceil($wait / 60)) . ' minutos o restablece tu contraseña.'),
            default => $this->fail($d['email'], 'Correo o contraseña incorrectos.'),
        };
    }

    private function fail(string $email, string $msg): Response
    {
        session()->flash('errors', ['email' => $msg]);
        session()->flash('old', ['email' => $email]);
        return redirect('/login');
    }

    private function afterLogin(): Response
    {
        $intended = session()->get('intended');
        session()->forget('intended');
        $u = auth()->user();
        $home = $u['is_superadmin'] ? '/saas' : '/app';
        if ($intended && str_starts_with($intended, $home)) {
            return redirect($intended);
        }
        return redirect($home);
    }

    public function showChallenge(Request $r): Response
    {
        if (!session()->get('auth.pending')) {
            return redirect('/login');
        }
        return view('auth/challenge');
    }

    public function challenge(Request $r): Response
    {
        $d = $this->validate($r, ['code' => 'required|max:20']);
        if (!auth()->attemptMfa($d['code'], $r)) {
            if (!session()->get('auth.pending')) {
                flash('error', 'La verificación expiró. Inicia sesión de nuevo.');
                return redirect('/login');
            }
            session()->flash('errors', ['code' => 'Código incorrecto.']);
            return redirect('/mfa/challenge');
        }
        return $this->afterLogin();
    }

    public function logout(Request $r): Response
    {
        auth()->logout();
        flash('success', 'Sesión cerrada.');
        return redirect('/login');
    }

    public function showForgot(Request $r): Response
    {
        return view('auth/forgot');
    }

    public function forgot(Request $r): Response
    {
        $d = $this->validate($r, ['email' => 'required|email']);
        $limiter = app()->make(\App\Core\RateLimiter::class);
        $key = 'reset|' . $r->ip();
        if (!$limiter->tooManyAttempts($key, 5)) {
            $limiter->hit($key, 3600);
            $this->service(AccountService::class)->sendResetLink($d['email']);
        }
        flash('success', 'Si el correo está registrado, recibirás un enlace para restablecer tu contraseña.');
        return redirect('/login');
    }

    public function showReset(Request $r): Response
    {
        return view('auth/reset', ['email' => (string) $r->input('email'), 'token' => (string) $r->input('token')]);
    }

    public function reset(Request $r): Response
    {
        $d = $this->validate($r, ['email' => 'required|email', 'token' => 'required|regex:/^[a-f0-9]{64}$/',
            'password' => 'required|password|confirmed']);
        if (!$this->service(AccountService::class)->resetPassword($d['email'], $d['token'], $d['password'])) {
            flash('error', 'El enlace no es válido o ya venció. Solicita uno nuevo.');
            return redirect('/forgot-password');
        }
        flash('success', 'Contraseña actualizada. Ya puedes iniciar sesión.');
        return redirect('/login');
    }
}
