<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Site;
use App\Support\LicenseVerifier;

/**
 * Where this Back Office stands with its licence from the MensaOS Admin portal, decided offline from the stored signed token.
 * Policy: trading is never stopped. In grace we warn. When the licence is expired, invalid, revoked or missing, the things that grow the
 * installation are blocked (new sites, publishing configuration) until it is renewed; sales, sync and reports carry on.
 * A fresh install may set itself up for `setup_days` before a first licence has to arrive.
 */
class LicenseGate
{
    public static function required(): bool
    {
        return (bool) config('backoffice.license.required');
    }

    /** @return array{state: string, days_left: ?int, limits: array<string, int>, features: list<string>, plan: ?string, message: ?string, checked_at: ?string, last_error: ?string} */
    public static function status(): array
    {
        $base = ['state' => 'not_required', 'days_left' => null, 'limits' => [], 'features' => [], 'plan' => null, 'message' => null, 'checked_at' => null, 'last_error' => null, 'expires_at' => null, 'grace_days' => null];
        if (! self::required()) {
            return $base;
        }
        $st = Setting::get('license') ?: [];
        $base['checked_at'] = $st['checked_at'] ?? null;
        $base['last_error'] = $st['last_error'] ?? null;
        if (! empty($st['remote_block'])) {
            return ['state' => 'revoked', 'message' => 'MensaOS has suspended this account or withdrawn its licence. Contact support.'] + $base;
        }
        if (empty($st['token'])) {
            $first = Setting::get('license_first_seen');
            if (! $first) {
                Setting::put('license_first_seen', $first = now()->toIso8601String());
            }
            $left = (int) config('backoffice.license.setup_days', 14) - (int) \Illuminate\Support\Carbon::parse($first)->diffInDays(now());

            return $left > 0 ? ['state' => 'setup', 'days_left' => $left, 'message' => "No licence yet. You have $left day(s) to finish setting up."] + $base
                : ['state' => 'missing', 'message' => 'No licence has been received from MensaOS.'] + $base;
        }
        $r = LicenseVerifier::check((string) $st['token'], (string) config('backoffice.license.public_key'));
        $p = $r['payload'] ?? [];
        $out = ['state' => $r['state'], 'days_left' => $r['days_left'], 'limits' => (array) ($p['limits'] ?? []), 'features' => (array) ($p['features'] ?? []), 'plan' => $p['plan'] ?? null, 'expires_at' => isset($p['expires_at']) ? gmdate('c', (int) $p['expires_at']) : null, 'grace_days' => isset($p['grace_days']) ? (int) $p['grace_days'] : null] + $base;
        $out['message'] = match ($r['state']) {
            'grace' => 'Your licence has run out. Renew it soon: new sites and publishing will be blocked when the grace period ends.',
            'expired' => 'Your licence has expired. New sites and publishing are blocked until it is renewed. Sales are not affected.',
            'invalid' => 'The licence on file cannot be verified. Check the date on this server, then contact support.',
            default => $r['days_left'] !== null && $r['days_left'] <= 7 ? 'Your licence ends in '.max(0, $r['days_left']).' day(s).' : null,
        };

        return $out;
    }

    /**
     * What the tills are told with every heartbeat so their sign-in screen can show it. Dates, not a count of days, so a till that is offline
     * still counts down correctly; it never carries the signed licence itself. Tills only warn: trading is never stopped.
     *
     * @return array{state: string, plan: ?string, expires_at: ?string, grace_days: ?int, message: ?string, modules: ?list<string>, terminals: ?int, tills: ?int, waiter_terminals: ?int}
     */
    public static function forTills(): array
    {
        $s = self::status();

        return ['state' => $s['state'], 'plan' => $s['plan'], 'expires_at' => $s['expires_at'], 'grace_days' => $s['grace_days'], 'message' => $s['message'], 'modules' => self::modules(), 'terminals' => $s['limits']['terminals'] ?? null, 'tills' => $s['limits']['tills'] ?? ($s['limits']['terminals'] ?? null), 'waiter_terminals' => $s['limits']['waiter_terminals'] ?? null];
    }

    /**
     * The modules this installation is licensed for, or null when everything is allowed: no licence required (a development install), or an older
     * licence that does not list modules at all. An expired or missing licence does not take modules away: trading is never stopped.
     *
     * @return list<string>|null
     */
    public static function modules(): ?array
    {
        if (! self::required()) {
            return null;
        }
        $st = Setting::get('license') ?: [];
        if (empty($st['token'])) {
            return null;                                  // still in setup: nothing is taken away before a first licence arrives
        }
        $r = LicenseVerifier::check((string) $st['token'], (string) config('backoffice.license.public_key'));
        $p = $r['payload'] ?? null;
        if (! is_array($p) || ! array_key_exists('modules', $p)) {
            return null;
        }

        return array_values(array_map('strval', (array) $p['modules']));
    }

    public static function has(string $module): bool
    {
        $m = self::modules();

        return $m === null || $module === 'core' || in_array($module, $m, true);
    }

    /** Which module a permission belongs to, or null for the always-included core. */
    public static function moduleOfPermission(string $permission): ?string
    {
        $area = strstr($permission, '.', true) ?: $permission;
        foreach ((array) config('backoffice.license.permission_modules') as $module => $areas) {
            if (in_array($area, $areas, true)) {
                return $module;
            }
        }

        return null;
    }

    /** Which module a web route belongs to (for pages that share a permission with the core), or null. */
    public static function moduleOfRoute(?string $name): ?string
    {
        foreach ((array) config('backoffice.license.route_modules') as $module => $patterns) {
            foreach ($patterns as $pat) {
                if ($name !== null && \Illuminate\Support\Str::is($pat, $name)) {
                    return $module;
                }
            }
        }

        return null;
    }

    public static function blocking(?array $s = null): bool
    {
        return in_array(($s ?? self::status())['state'], ['expired', 'invalid', 'revoked', 'missing'], true);
    }

    /** A plain reason when `$what` ('site' or 'config') is not allowed right now, otherwise null. */
    public static function blocks(string $what): ?string
    {
        if (UpdatePolicy::blocking()) {
            return ($what === 'site' ? 'New sites cannot be added' : ($what === 'terminal' ? 'New tills cannot be connected' : 'Configuration cannot be published')).': '.lcfirst((string) UpdatePolicy::status()['message']);
        }
        $s = self::status();
        if (self::blocking($s)) {
            return ($what === 'site' ? 'New sites cannot be added' : ($what === 'terminal' ? 'New tills cannot be connected' : 'Configuration cannot be published')).': '.lcfirst((string) $s['message']);
        }
        if ($what === 'terminal' && isset($s['limits']['terminals']) && \App\Models\Terminal::count() >= (int) $s['limits']['terminals']) {
            return 'Your plan allows '.$s['limits']['terminals'].' till(s). Upgrade the plan to connect more.';
        }
        if ($what === 'site' && isset($s['limits']['sites']) && Site::where('is_active', true)->count() >= (int) $s['limits']['sites']) {
            return 'Your plan allows '.$s['limits']['sites'].' site(s). Upgrade the plan to add more.';
        }

        return null;
    }
}
