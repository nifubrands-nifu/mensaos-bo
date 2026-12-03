<?php

namespace App\Services\Access;

use App\Models\Designation;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserDesignation;
use App\Models\UserPermission;
use Illuminate\Support\Carbon;

/**
 * Decides whether a person may do something, and says why.
 * Order: not active -> owner (everything) -> security policy deny -> the person's own Deny -> the person's own Allow
 *        -> designation Deny -> designation Allow -> default deny. A Deny always beats an Allow at the same level.
 */
class AccessEngine
{
    /** Bumped by every change to access data so cached answers for the current request are dropped. */
    public static int $epoch = 0;

    public static function flush(): void
    {
        self::$epoch++;
    }

    /** @return array{deny: list<string>, max_override_days: int, critical_approval: bool, owner_only: list<string>} */
    public static function policies(): array
    {
        $p = (array) (Setting::get('access.policies') ?? []);

        return ['deny' => array_values((array) ($p['deny'] ?? [])), 'max_override_days' => (int) ($p['max_override_days'] ?? 90), 'critical_approval' => (bool) ($p['critical_approval'] ?? true), 'owner_only' => array_values((array) ($p['owner_only'] ?? []))];
    }

    /**
     * Everything that can grant or refuse something to this person right now.
     *
     * @return array{owner: bool, designations: list<array{code: string, name: string, via: string, sites: ?array, grants: array<string, array{effect: string, conditions: ?array}>}>, overrides: list<UserPermission>}
     */
    public static function resolve(User $u, ?Carbon $at = null): array
    {
        static $memo = [];
        $at ??= now();
        $key = $u->id.'|'.$u->role.'|'.self::$epoch.'|'.$at->format('YmdHi');
        if (isset($memo[$key]) && $u->exists) {
            return $memo[$key];
        }
        $memo = array_filter($memo, fn ($k) => str_contains($k, '|'.self::$epoch.'|'), ARRAY_FILTER_USE_KEY);

        $out = ['owner' => false, 'designations' => [], 'overrides' => []];
        $main = Designation::with('grants')->where('code', $u->role)->first();
        if ($main) {
            if ($main->is_protected) {
                $out['owner'] = true;
            } elseif ($main->is_active) {
                $out['designations'][] = self::pack($main, 'main role', null);
            }
        } else { // a role that exists only in the built-in config (no designation row yet)
            $p = (array) config("backoffice.roles.{$u->role}", []);
            if (in_array('*', $p, true)) {
                $out['owner'] = true;
            } elseif ($p) {
                $out['designations'][] = ['code' => $u->role, 'name' => $u->role, 'via' => 'main role', 'sites' => null, 'grants' => collect($p)->mapWithKeys(fn ($c) => [$c => ['effect' => 'allow', 'conditions' => null]])->all()];
            }
        }
        if ($u->exists) {
            foreach (UserDesignation::with('designation.grants')->where('user_id', $u->id)->get() as $ud) {
                if ($ud->designation?->is_active && ! $ud->designation->is_protected && $ud->isCurrent($at)) {
                    $out['designations'][] = self::pack($ud->designation, 'extra designation', $ud->site_ids ?: null);
                }
            }
            $out['overrides'] = UserPermission::where('user_id', $u->id)->get()->filter(fn ($o) => $o->isLive($at))->values()->all();
        }

        return $memo[$key] = $out;
    }

    /** @return array{code: string, name: string, via: string, sites: ?array, grants: array<string, array{effect: string, conditions: ?array}>} */
    private static function pack(Designation $d, string $via, ?array $sites): array
    {
        return ['code' => $d->code, 'name' => $d->name, 'via' => $via, 'sites' => $sites, 'grants' => $d->grants->mapWithKeys(fn ($g) => [$g->permission => ['effect' => $g->effect, 'conditions' => $g->conditions]])->all()];
    }

    /** @return array{allowed: bool, source: string, reason: string} */
    public static function evaluate(User $u, string $permission, ?int $siteId = null, ?Carbon $at = null): array
    {
        $at ??= now();
        $res = fn (bool $a, string $s, string $r) => ['allowed' => $a, 'source' => $s, 'reason' => $r];
        if (! $u->is_active) {
            return $res(false, 'inactive', 'The account is switched off.');
        }
        if ($u->bo_access === false) {   // null = a just-created model that has not re-read the column default (true)
            return $res(false, 'inactive', 'The person has no Back Office access.');
        }
        $r = self::resolve($u, $at);
        if ($r['owner']) {
            return $res(true, 'owner', 'Owners can do everything.');
        }
        $pol = self::policies();
        if (in_array($permission, $pol['deny'], true) || in_array($permission, $pol['owner_only'], true)) {
            return $res(false, 'policy', 'A security policy keeps this permission for owners only.');
        }
        foreach ([['deny', false], ['allow', true]] as [$effect, $allowed]) {
            foreach ($r['overrides'] as $o) {
                if ($o->permission === $permission && $o->effect === $effect && self::scopeOk($o->site_ids, $siteId) && self::conditionsOk($o->conditions, $at)) {
                    return $res($allowed, 'user-'.$effect, 'A personal '.strtoupper($effect).' on this person'.($o->reason ? ' ("'.$o->reason.'")' : '').'.');
                }
            }
        }
        foreach ([['deny', false], ['allow', true]] as [$effect, $allowed]) {
            foreach ($r['designations'] as $d) {
                $g = $d['grants'][$permission] ?? null;
                if ($g && $g['effect'] === $effect && self::scopeOk($d['sites'], $siteId) && self::conditionsOk($g['conditions'], $at)) {
                    return $res($allowed, 'designation-'.$effect, ucfirst($effect).' from '.$d['name'].' ('.$d['via'].').');
                }
            }
        }

        return $res(false, 'default', 'Nothing grants this permission.');
    }

    public static function allows(User $u, string $permission, ?int $siteId = null, ?Carbon $at = null): bool
    {
        // A module the installation is not licensed for is off for everyone, owners included.
        if (($m = \App\Services\LicenseGate::moduleOfPermission($permission)) && ! \App\Services\LicenseGate::has($m)) {
            return false;
        }

        return self::evaluate($u, $permission, $siteId, $at)['allowed'];
    }

    /** @return list<string> */
    public static function effective(User $u, ?int $siteId = null, ?Carbon $at = null): array
    {
        return array_values(array_filter(array_keys(AccessCatalogue::codes()), fn ($c) => self::allows($u, $c, $siteId, $at)));
    }

    /** @param ?array<int> $sites */
    private static function scopeOk(?array $sites, ?int $siteId): bool
    {
        return ! $sites || $siteId === null || in_array($siteId, array_map('intval', $sites), true);
    }

    /** @param ?array{days?: list<int>, from?: string, to?: string} $c */
    public static function conditionsOk(?array $c, Carbon $at): bool
    {
        if (! $c) {
            return true;
        }
        if (! empty($c['days']) && ! in_array((int) $at->isoWeekday(), array_map('intval', $c['days']), true)) {
            return false;
        }
        if (! empty($c['from']) && ! empty($c['to'])) {
            $t = $at->format('H:i');
            $in = $c['from'] <= $c['to'] ? ($t >= $c['from'] && $t <= $c['to']) : ($t >= $c['from'] || $t <= $c['to']);
            if (! $in) {
                return false;
            }
        }

        return true;
    }

    public static function describe(?array $c): string
    {
        if (! $c) {
            return '';
        }
        $names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $bits = [];
        if (! empty($c['days'])) {
            $bits[] = implode(', ', array_map(fn ($d) => $names[(int) $d] ?? $d, $c['days']));
        }
        if (! empty($c['from']) && ! empty($c['to'])) {
            $bits[] = $c['from'].'–'.$c['to'];
        }

        return implode(' · ', $bits);
    }
}
