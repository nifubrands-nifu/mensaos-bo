<?php

namespace App\Http\Middleware;

use App\Services\Audit;
use App\Services\SupportAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** For the MensaOS support user only: the window must still be open, nothing may be changed, and every page viewed is recorded. */
class SupportWindow
{
    public function handle(Request $request, Closure $next)
    {
        $u = Auth::user();
        if (! SupportAccess::isSupportUser($u)) {
            return $next($request);
        }
        if (! SupportAccess::window()) {
            app(SupportAccess::class)->end('expired');
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login')->withErrors(['email' => 'The support session has ended.']);
        }
        if (! $request->isMethodSafe() && ! $request->is('logout', 'support/end')) {
            abort(403, 'Support access is read-only.');
        }
        if ($request->isMethod('GET')) {
            Audit::record('support.view', 'page', null, null, ['path' => '/'.ltrim($request->path(), '/')]);
        }

        return $next($request);
    }
}
