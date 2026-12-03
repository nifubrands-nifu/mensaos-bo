<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivationCode;
use App\Models\Site;
use App\Models\Terminal;
use App\Models\User;
use App\Services\LicenseGate;
use App\Services\LoginGuard;
use App\Services\Audit;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Desktop POS setup. The restaurant types the one-time code; the POS gets its site token and names.
 * Only the primary terminal activates against the cloud (clients and phones pair with the primary), so a code
 * issues a fresh token: a replaced primary till simply activates again and the old token stops working.
 */
class ActivationController extends Controller
{
    public function activate(Request $r): JsonResponse
    {
        $in = $r->validate(['code' => ['required', 'string', 'max:40'], 'terminal' => ['nullable', 'regex:/^[A-Za-z0-9_-]{1,40}$/'], 'app_version' => ['nullable', 'string', 'max:40']]);

        return DB::transaction(function () use ($in, $r) {
            $row = ActivationCode::where('code_hash', ActivationCode::hash($in['code']))->lockForUpdate()->first();
            if (! $row || $row->used_at) {
                throw new ApiError('That activation code is not valid. Ask for a new one.', 'BAD_CODE', 422);
            }
            if ($row->expires_at->isPast()) {
                throw new ApiError('That activation code has expired. Ask for a new one.', 'CODE_EXPIRED', 422);
            }
            $site = $row->site;
            if (! $site || ! $site->is_active) {
                throw new ApiError('This site is switched off.', 'SITE_INACTIVE', 403);
            }
            $terminal = $in['terminal'] ?? 'POS-1';
            $row->forceFill(['used_at' => now(), 'used_by_terminal' => $terminal])->save();
            if (! Terminal::where('site_id', $site->id)->where('code', $terminal)->exists() && ($why = LicenseGate::blocks('terminal'))) {
                throw new ApiError($why, 'LICENSE', 403);
            }
            Terminal::firstOrCreate(['site_id' => $site->id, 'code' => $terminal], ['app_version' => $in['app_version'] ?? null]);
            $token = $site->issueToken();
            Audit::record('site.activated', 'site', $site->code, null, ['terminal' => $terminal], null, $site->id);

            return response()->json(['ok' => true, 'site' => ['code' => $site->code, 'name' => $site->name, 'timezone' => $site->timezone, 'currency' => $site->currency], 'token' => $token, 'terminal' => $terminal, 'cloud_url' => rtrim($r->getSchemeAndHttpHost(), '/')]);
        });
    }

    /**
     * First-run setup with the Back Office sign-in (e.g. the default Admin) instead of a one-time code. Creates the main site when the
     * database has none, and registers the terminal. Same answer as activate().
     */
    public function connect(Request $r): JsonResponse
    {
        $in = $r->validate(['username' => ['required', 'string', 'max:190'], 'password' => ['required', 'string', 'max:200'], 'site_code' => ['nullable', 'regex:/^[A-Za-z0-9_-]{1,40}$/'],
            'terminal' => ['nullable', 'regex:/^[A-Za-z0-9_-]{1,40}$/'], 'app_version' => ['nullable', 'string', 'max:40']]);
        if (($wait = LoginGuard::secondsLeft($in['username'], $r->ip())) > 0) {
            throw new ApiError('Too many wrong attempts. Try again in '.max(1, (int) ceil($wait / 60)).' minute(s).', 'LOCKED', 429);
        }
        $user = User::where(fn ($q) => $q->where('username', $in['username'])->orWhere('email', $in['username']))->where('is_active', true)->first();
        if (! $user || ! Hash::check($in['password'], $user->password)) {
            LoginGuard::fail($in['username'], $r->ip());
            Audit::record('auth.failed', 'login', null, null, ['via' => 'pos-connect']);
            throw new ApiError('Wrong username or password.', 'BAD_LOGIN', 401);
        }
        if (! $user->allows('sites.manage')) {
            throw new ApiError('This account may not connect a till to the server.', 'FORBIDDEN', 403);
        }
        LoginGuard::clear($in['username'], $r->ip());

        return DB::transaction(function () use ($in, $r, $user) {
            $q = Site::visibleTo($user)->where('is_active', true);
            $site = isset($in['site_code']) ? (clone $q)->where('code', $in['site_code'])->first() : (clone $q)->orderBy('id')->first();
            if (! $site && ! isset($in['site_code']) && ! Site::query()->exists()) {
                if ($why = LicenseGate::blocks('site')) {
                    throw new ApiError($why, 'LICENSE', 403);
                }
                $site = Site::create(['code' => 'MAIN', 'name' => 'Main site', 'timezone' => config('app.timezone', 'UTC'), 'currency' => 'KES', 'is_active' => true]);
            }
            if (! $site) {
                throw new ApiError('No active site found for this account'.(isset($in['site_code']) ? ' with that code.' : '. Create one in the Back Office first.'), 'NO_SITE', 404);
            }
            $terminal = $in['terminal'] ?? 'POS-1';
            Terminal::firstOrCreate(['site_id' => $site->id, 'code' => $terminal], ['app_version' => $in['app_version'] ?? null]);
            $token = $site->issueToken();
            Audit::record('site.connected', 'site', $site->code, null, ['terminal' => $terminal, 'by' => $user->username ?? $user->email], null, $site->id);

            return response()->json(['ok' => true, 'site' => ['code' => $site->code, 'name' => $site->name, 'timezone' => $site->timezone, 'currency' => $site->currency], 'token' => $token, 'terminal' => $terminal, 'cloud_url' => rtrim($r->getSchemeAndHttpHost(), '/')]);
        });
    }
}
