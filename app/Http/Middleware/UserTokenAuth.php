<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\UserTokens;
use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** The phone apps: `Authorization: Bearer ut_…` is a user, for one app. Usage: `user.token:stock`. */
class UserTokenAuth
{
    public function handle(Request $request, Closure $next, string ...$apps)
    {
        $row = UserTokens::find((string) $request->bearerToken());
        $user = $row ? User::where('is_active', true)->find($row->user_id) : null;
        if (! $row || ! $user) {
            throw new ApiError('Please sign in again.', 'TOKEN_INVALID', 401);
        }
        if ($apps && ! in_array($row->app, $apps, true)) {
            throw new ApiError('This sign-in is for another app.', 'WRONG_APP', 403);
        }
        if (\App\Services\AppDevices::required()) {
            $device = $row->app_device_id ? \App\Models\AppDevice::find($row->app_device_id) : null;
            if (! $device || ! $device->isRegistered()) {
                throw new ApiError('This device has been removed. Set it up again with a new code.', 'DEVICE_REVOKED', 401);
            }
            \App\Services\AppDevices::touch($device, $request->ip());
        }
        UserTokens::touch($row, $request->ip());
        Auth::setUser($user);
        $request->attributes->set('user_token', $row);

        return $next($request);
    }
}
