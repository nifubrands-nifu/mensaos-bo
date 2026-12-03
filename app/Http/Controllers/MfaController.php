<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Audit;
use App\Services\LoginGuard;
use App\Services\MfaService;
use App\Services\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class MfaController extends Controller
{
    public function __construct(private readonly MfaService $mfa) {}

    /** Sign-in step two: the code from the phone. */
    public function challenge()
    {
        return session('mfa_user') ? view('mfa.challenge') : redirect('/login');
    }

    public function verify(Request $r)
    {
        $in = $r->validate(['code' => ['required', 'string', 'max:12']]);
        $u = ($id = $r->session()->get('mfa_user')) ? User::find($id) : null;
        if (! $u) {
            return redirect('/login');
        }
        $key = 'mfa:'.$u->id;
        if (($wait = LoginGuard::secondsLeft($key, $r->ip())) > 0) {
            return back()->withErrors(['code' => 'Too many wrong codes. Try again in '.max(1, (int) ceil($wait / 60)).' minute(s).']);
        }
        if (! $this->mfa->check($u, $in['code'])) {
            LoginGuard::fail($key, $r->ip());
            Audit::record('auth.mfa_failed', 'user', $u->id);

            return back()->withErrors(['code' => 'That code did not work.']);
        }
        LoginGuard::clear($key, $r->ip());
        Auth::login($u, (bool) $r->session()->pull('mfa_remember', false));
        $r->session()->forget('mfa_user');
        $r->session()->regenerate();
        Audit::record('auth.login');

        return redirect()->intended('/');
    }

    public function show(Request $r)
    {
        $u = $r->user();
        $on = $this->mfa->enrolled($u);
        $secret = $on ? null : ($this->mfa->pendingSecret($u) ?: $this->mfa->begin($u));

        return view('mfa.setup', ['on' => $on, 'secret' => $secret, 'uri' => $secret ? Totp::uri($secret, $u->email ?: $u->username) : null, 'required' => $this->mfa->required($u)]);
    }

    public function confirm(Request $r)
    {
        $in = $r->validate(['code' => ['required', 'string', 'max:12']]);
        if (! $this->mfa->check($r->user(), $in['code'], true)) {
            return back()->withErrors(['code' => 'That code did not match. Check the phone clock and try the next code.']);
        }

        return redirect('/account/mfa')->with('ok', 'Two-step sign-in is on.');
    }

    public function off(Request $r)
    {
        $u = $r->user();
        $r->validate(['password' => ['required', 'string']]);
        if (! \Illuminate\Support\Facades\Hash::check((string) $r->input('password'), $u->password) || $this->mfa->required($u)) {
            return back()->withErrors(['password' => $this->mfa->required($u) ? 'Your role must keep two-step sign-in on.' : 'Wrong password.']);
        }
        $this->mfa->disable($u, $u);

        return redirect('/account/mfa')->with('ok', 'Two-step sign-in is off.');
    }
}
