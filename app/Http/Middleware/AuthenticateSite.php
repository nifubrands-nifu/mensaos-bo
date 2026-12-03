<?php

namespace App\Http\Middleware;

use App\Models\Site;
use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;

/** The POS authenticates with its site token (Authorization: Bearer ...). The site, never a user, is the caller. */
class AuthenticateSite
{
    public function handle(Request $request, Closure $next)
    {
        $token = (string) $request->bearerToken();
        $site = $token !== '' ? Site::byToken($token) : null;
        if (! $site) {
            throw new ApiError('The site token is missing or wrong.', 'UNAUTHENTICATED', 401);
        }
        if (! $site->is_active) {
            throw new ApiError('This site is switched off.', 'SITE_INACTIVE', 403);
        }
        // The main till reports its epoch. A promoted backup reports a higher one and takes the site over; the old main till (lower) is refused.
        $epoch = max(1, (int) $request->header('X-Primary-Epoch', 1));
        if ($epoch < (int) $site->primary_epoch) {
            throw new ApiError('Another till has taken over as this restaurant\'s main till. This till no longer syncs.', 'STALE_PRIMARY', 409, ['epoch' => (int) $site->primary_epoch]);
        }
        if ($epoch > (int) $site->primary_epoch) {
            $site->forceFill(['primary_epoch' => $epoch])->save();
            \App\Services\Audit::record('site.primary_changed', 'site', $site->code, null, ['epoch' => $epoch, 'terminal' => (string) $request->input('terminal', $request->query('terminal', ''))], null, $site->id);
        }
        $request->attributes->set('site', $site);

        return $next($request);
    }
}
