<?php

namespace App\Http\Controllers;

use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function form()
    {
        return view('login');
    }

    public function login(Request $r)
    {
        $c = $r->validate(['email' => ['required', 'string', 'max:190'], 'password' => ['required', 'string', 'max:200']]);
        // The first box takes an email address or a username (the default Admin signs in as "Admin").
        $field = str_contains($c['email'], '@') ? 'email' : 'username';
        $cred = [$field => trim($c['email']), 'password' => $c['password']];
        if (($wait = \App\Services\LoginGuard::secondsLeft($c['email'], $r->ip())) > 0) {
            return back()->withErrors(['email' => 'Too many wrong attempts. Try again in '.max(1, (int) ceil($wait / 60)).' minute(s).'])->onlyInput('email');
        }
        if (! Auth::attempt($cred + ['is_active' => true, 'bo_access' => true], $r->boolean('remember'))) {
            $locked = \App\Services\LoginGuard::fail($c['email'], $r->ip());
            Audit::record($locked ? 'auth.locked' : 'auth.failed', 'login', null, null, ['email' => \App\Services\Ops\Redactor::text($c['email'])]);

            return back()->withErrors(['email' => 'Wrong email, username or password.'])->onlyInput('email');
        }
        \App\Services\LoginGuard::clear($c['email'], $r->ip());
        $u = Auth::user();
        if (app(\App\Services\MfaService::class)->enrolled($u)) {   // password was right: hold the sign-in until the code is too
            Auth::logout();
            $r->session()->regenerate();
            $r->session()->put(['mfa_user' => $u->id, 'mfa_remember' => $r->boolean('remember')]);

            return redirect('/login/mfa');
        }
        $r->session()->regenerate();
        Audit::record('auth.login');

        return redirect()->intended('/');
    }

    public function logout(Request $r)
    {
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return redirect('/login');
    }
}
