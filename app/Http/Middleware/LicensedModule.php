<?php

namespace App\Http\Middleware;

use App\Services\LicenseGate;
use Closure;
use Illuminate\Http\Request;

/**
 * Keeps people out of pages of a module this installation is not licensed for. Used two ways: `licensed:owner_app` on a route group, and, with no
 * argument, on every web page, where the route's name decides (see backoffice.license.route_modules).
 */
class LicensedModule
{
    public function handle(Request $request, Closure $next, ?string $module = null)
    {
        $module ??= LicenseGate::moduleOfRoute($request->route()?->getName());
        if ($module && ! LicenseGate::has($module)) {
            $msg = 'This is not part of your MensaOS licence. Ask MensaOS to add it.';
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['ok' => false, 'code' => 'NOT_LICENSED', 'error' => $msg], 403);
            }
            abort(403, $msg);
        }

        return $next($request);
    }
}
