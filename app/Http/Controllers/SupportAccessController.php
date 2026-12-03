<?php

namespace App\Http\Controllers;

use App\Services\SupportAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SupportAccessController extends Controller
{
    public function enter(Request $r, SupportAccess $svc)
    {
        $why = $svc->enter($r, (string) $r->query('t', ''));

        return $why ? redirect('/login')->withErrors(['email' => $why]) : redirect('/');
    }

    /** The customer's owner (or the support user) ends the window now. */
    public function end(Request $r, SupportAccess $svc)
    {
        $u = $r->user();
        abort_unless($u->role === 'owner' || SupportAccess::isSupportUser($u), 403, 'Only an owner can end a support session.');
        $svc->end('end', $u->id);
        if (SupportAccess::isSupportUser($u)) {
            Auth::logout();
            $r->session()->invalidate();
            $r->session()->regenerateToken();

            return redirect('/login');
        }

        return back()->with('ok', 'Support access ended.');
    }
}
