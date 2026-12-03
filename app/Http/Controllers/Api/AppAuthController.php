<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use App\Services\Audit;
use App\Services\LoginGuard;
use App\Services\UserTokens;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/** Sign-in for the phone apps. Same accounts, same lockout and the same permissions as the Back Office website. */
class AppAuthController extends Controller
{
    /** What a person needs to be allowed into each app at all. */
    public const NEEDS = ['stock' => 'stock.adjust', 'owner' => 'sales.view'];

    public function login(Request $r): JsonResponse
    {
        $in = $r->validate(['email' => ['required', 'email', 'max:190'], 'password' => ['required', 'string', 'max:200'], 'app' => ['required', 'in:'.implode(',', UserTokens::APPS)], 'device_name' => ['nullable', 'string', 'max:60']]);
        if (($wait = LoginGuard::secondsLeft($in['email'], $r->ip())) > 0) {
            throw new ApiError('Too many wrong attempts. Try again in '.max(1, (int) ceil($wait / 60)).' minute(s).', 'LOCKED', 429);
        }
        $user = User::where('email', $in['email'])->where('is_active', true)->first();
        if (! $user || ! Hash::check($in['password'], $user->password)) {
            LoginGuard::fail($in['email'], $r->ip());
            Audit::record('auth.failed', 'login', null, null, ['via' => 'app']);
            throw new ApiError('Wrong email or password.', 'BAD_LOGIN', 401);
        }
        if ($in['app'] === 'staff') {
            // Every employee may use the staff app, as long as HR has linked their login to their employee record.
            if (! Employee::where('user_id', $user->id)->where('status', 'active')->exists()) {
                throw new ApiError('Your login is not linked to an active employee record. Ask HR to link it.', 'NO_EMPLOYEE', 403);
            }
        } elseif (! $user->allows(self::NEEDS[$in['app']])) {
            throw new ApiError('Your role cannot use this app.', 'FORBIDDEN', 403);
        }
        LoginGuard::clear($in['email'], $r->ip());
        $t = UserTokens::issue($user, $in['app'], $in['device_name'] ?? null, $r->ip());
        \Illuminate\Support\Facades\Auth::setUser($user);
        Audit::record('auth.login', 'user', $user->id, null, ['via' => 'app', 'app' => $in['app']]);

        return response()->json(['ok' => true] + $t + ['user' => ['id' => $user->id, 'name' => $user->name, 'role' => $user->role], 'permissions' => $user->permissions()]);
    }

    public function logout(Request $r): JsonResponse
    {
        UserTokens::revoke($r->attributes->get('user_token')->id);

        return response()->json(['ok' => true]);
    }

    public function me(Request $r): JsonResponse
    {
        $u = $r->user();

        return response()->json(['ok' => true, 'user' => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role], 'permissions' => $u->permissions()]);
    }
}
