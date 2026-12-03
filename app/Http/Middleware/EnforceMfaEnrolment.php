<?php

namespace App\Http\Middleware;

use App\Services\MfaService;
use Closure;
use Illuminate\Http\Request;

/** A signed-in user the policy requires to have two-step sign-in is held on the set-up page until they turn it on. */
class EnforceMfaEnrolment
{
    public function handle(Request $r, Closure $next)
    {
        $u = $r->user();
        if ($u && ! $r->is('account/mfa*', 'logout', 'login*') && app(MfaService::class)->required($u) && ! app(MfaService::class)->enrolled($u)) {
            return redirect('/account/mfa')->with('err', 'Your role must use two-step sign-in. Set it up to continue.');
        }

        return $next($r);
    }
}
