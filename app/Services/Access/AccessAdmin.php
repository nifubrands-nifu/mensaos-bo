<?php

namespace App\Services\Access;

use App\Models\AccessReview;
use App\Models\AccessReviewItem;
use App\Models\Designation;
use App\Models\DesignationPermission;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserDesignation;
use App\Models\UserPermission;
use App\Services\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Every change to who can do what. Each one checks the protections, writes the audit trail and drops cached decisions. */
class AccessAdmin
{
    private static function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private static function reason(?string $r, string $field = 'reason'): string
    {
        $r = trim((string) $r);
        if (mb_strlen($r) < 3) {
            self::fail($field, 'Say why (a few words) — it goes in the audit trail.');
        }

        return mb_substr($r, 0, 255);
    }

    /** You can only hand out what you hold yourself (owners can hand out anything). */
    private static function canGrant(User $by, string $perm): void
    {
        if (! $by->isOwner() && ! $by->allows($perm)) {
            self::fail('permission', "You cannot grant \"{$perm}\" because you do not hold it yourself.");
        }
    }

    // ---------------------------------------------------------------- designations

    /** @return array<string, array{effect: string, conditions: ?array}> */
    public static function grantsOf(Designation $d): array
    {
        return $d->grants()->get()->mapWithKeys(fn ($g) => [$g->permission => ['effect' => $g->effect, 'conditions' => $g->conditions]])->all();
    }

    /** What the form posted: perm[code] = ''|allow|deny, days[code][], from[code], to[code]. @return array<string, array{effect: string, conditions: ?array}> */
    public static function parseGrants(array $perm, array $days = [], array $from = [], array $to = []): array
    {
        $out = [];
        foreach ($perm as $code => $effect) {
            if (! AccessCatalogue::exists((string) $code) || ! in_array($effect, ['allow', 'deny'], true)) {
                continue;
            }
            $c = [];
            $d = array_values(array_filter(array_map('intval', (array) ($days[$code] ?? [])), fn ($x) => $x >= 1 && $x <= 7));
            if ($d) {
                $c['days'] = $d;
            }
            $f = (string) ($from[$code] ?? '');
            $t = (string) ($to[$code] ?? '');
            if (preg_match('/^\d{2}:\d{2}$/', $f) && preg_match('/^\d{2}:\d{2}$/', $t)) {
                $c['from'] = $f;
                $c['to'] = $t;
            }
            $out[(string) $code] = ['effect' => $effect, 'conditions' => $c ?: null];
        }

        return $out;
    }

    /**
     * What a change would do before it is saved.
     *
     * @param  array<string, array{effect: string, conditions: ?array}>  $new
     * @return array{added: list<string>, removed: list<string>, changed: list<string>, people: int, self: bool}
     */
    public static function impact(Designation $d, array $new, ?User $by = null): array
    {
        $old = self::grantsOf($d);
        $added = $removed = $changed = [];
        foreach ($new as $c => $g) {
            if (! isset($old[$c])) {
                $added[] = $c;
            } elseif ($old[$c]['effect'] !== $g['effect'] || ($old[$c]['conditions'] ?? null) != ($g['conditions'] ?? null)) {
                $changed[] = $c;
            }
        }
        $removed = array_values(array_diff(array_keys($old), array_keys($new)));
        $people = User::where('role', $d->code)->count() + UserDesignation::where('designation_id', $d->id)->count();

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed, 'people' => $people, 'self' => $by && ($by->role === $d->code || UserDesignation::where('designation_id', $d->id)->where('user_id', $by->id)->exists())];
    }

    public static function createDesignation(User $by, string $name, ?string $code, ?string $description, ?int $copyFrom = null): Designation
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            self::fail('name', 'Give the designation a name (up to 80 characters).');
        }
        $code = Str::slug($code ?: $name, '_');
        if (! preg_match('/^[a-z][a-z0-9_]{1,39}$/', $code)) {
            self::fail('code', 'The code must start with a letter and use 2 to 40 letters, digits or underscores.');
        }
        if (Designation::where('code', $code)->exists() || array_key_exists($code, (array) config('backoffice.roles'))) {
            self::fail('code', 'That code is already used by another designation.');
        }

        return DB::transaction(function () use ($by, $name, $code, $description, $copyFrom) {
            $d = Designation::create(['code' => $code, 'name' => $name, 'description' => $description ? mb_substr($description, 0, 255) : null, 'is_system' => false, 'is_protected' => false, 'is_active' => true, 'version' => 1]);
            $n = 0;
            if ($copyFrom && ($src = Designation::find($copyFrom))) {
                foreach (self::grantsOf($src) as $p => $g) {
                    if ($src->is_protected) {
                        break;
                    }
                    self::canGrant($by, $p);
                    DesignationPermission::create(['designation_id' => $d->id, 'permission' => $p, 'effect' => $g['effect'], 'conditions' => $g['conditions']]);
                    $n++;
                }
            }
            AccessEngine::flush();
            Audit::record('perm.designation_created', 'designation', $d->code, null, ['name' => $d->name, 'copied_from' => $copyFrom ? Designation::find($copyFrom)?->code : null, 'grants' => $n]);

            return $d;
        });
    }

    /** Save a designation's details and grants. Needs the version the form was opened at, and a reason. @param array<string, array{effect: string, conditions: ?array}> $grants */
    public static function saveDesignation(User $by, Designation $d, string $name, ?string $description, array $grants, int $version, string $reason): Designation
    {
        $reason = self::reason($reason);
        if ($d->is_protected) {
            self::fail('designation', 'The owner designation always has everything and cannot be edited.');
        }
        if ($d->version !== $version) {
            self::fail('version', 'Someone else changed this designation while you were editing. Reload it and make your change again.');
        }
        if (trim($name) === '') {
            self::fail('name', 'Give the designation a name.');
        }
        $imp = self::impact($d, $grants, $by);
        if ($imp['self']) {
            self::fail('designation', 'You hold this designation yourself, so you cannot change what it gives. Ask another owner.');
        }
        foreach (array_merge($imp['added'], $imp['changed']) as $p) {
            if (($grants[$p]['effect'] ?? '') === 'allow') {
                self::canGrant($by, $p);
            }
        }

        return DB::transaction(function () use ($d, $name, $description, $grants, $reason, $imp) {
            $before = ['name' => $d->name, 'grants' => self::grantsOf($d)];
            $d->grants()->delete();
            foreach ($grants as $p => $g) {
                DesignationPermission::create(['designation_id' => $d->id, 'permission' => $p, 'effect' => $g['effect'], 'conditions' => $g['conditions']]);
            }
            $d->update(['name' => mb_substr(trim($name), 0, 80), 'description' => $description ? mb_substr($description, 0, 255) : null, 'version' => $d->version + 1]);
            AccessEngine::flush();
            Audit::record('perm.designation_updated', 'designation', $d->code, $before, ['name' => $d->name, 'grants' => $grants, 'added' => $imp['added'], 'removed' => $imp['removed'], 'changed' => $imp['changed'], 'people' => $imp['people']], $reason);

            return $d->fresh();
        });
    }

    public static function setActive(User $by, Designation $d, bool $active, string $reason): void
    {
        $reason = self::reason($reason);
        if ($d->is_protected) {
            self::fail('designation', 'The owner designation cannot be switched off.');
        }
        if (! $active && User::where('role', $d->code)->where('is_active', true)->exists()) {
            self::fail('designation', 'People still have this as their main role. Move them to another designation first.');
        }
        $d->update(['is_active' => $active, 'version' => $d->version + 1]);
        AccessEngine::flush();
        Audit::record($active ? 'perm.designation_activated' : 'perm.designation_deactivated', 'designation', $d->code, ['is_active' => ! $active], ['is_active' => $active], $reason);
    }

    public static function delete(User $by, Designation $d, string $reason): void
    {
        $reason = self::reason($reason);
        if ($d->is_system || $d->is_protected) {
            self::fail('designation', 'Built-in designations cannot be deleted. Switch them off instead.');
        }
        if (User::where('role', $d->code)->exists() || UserDesignation::where('designation_id', $d->id)->exists()) {
            self::fail('designation', 'People still hold this designation. Move them first.');
        }
        $before = ['name' => $d->name, 'grants' => self::grantsOf($d)];
        $d->delete();
        AccessEngine::flush();
        Audit::record('perm.designation_deleted', 'designation', $d->code, $before, null, $reason);
    }

    /** Put a built-in designation back to what the product ships with. */
    public static function resetToTemplate(User $by, Designation $d, string $reason): void
    {
        $reason = self::reason($reason);
        $tpl = config("backoffice.roles.{$d->code}");
        if (! $d->is_system || $d->is_protected || $tpl === null) {
            self::fail('designation', 'Only built-in designations have a template to go back to.');
        }
        $new = [];
        foreach ($tpl as $p) {
            if (AccessCatalogue::exists($p)) {
                $new[$p] = ['effect' => 'allow', 'conditions' => null];
            }
        }
        self::saveDesignation($by, $d, $d->name, $d->description, $new, $d->version, 'Reset to template: '.$reason);
    }

    // ---------------------------------------------------------------- people

    /** The extra designations a person holds on top of their main role. @param list<array{designation_id: int, valid_from: ?string, valid_to: ?string, site_ids: ?array, reason: ?string}> $rows */
    public static function setUserDesignations(User $by, User $u, array $rows, string $reason): void
    {
        $reason = self::reason($reason);
        if ($by->id === $u->id) {
            self::fail('designation', 'You cannot change your own access. Ask another administrator.');
        }
        $keep = [];
        $before = UserDesignation::where('user_id', $u->id)->with('designation')->get()->map(fn ($x) => ['code' => $x->designation->code, 'from' => $x->valid_from?->toDateString(), 'to' => $x->valid_to?->toDateString(), 'sites' => $x->site_ids])->all();
        foreach ($rows as $r) {
            $d = Designation::find($r['designation_id'] ?? 0);
            if (! $d || $d->is_protected || ! $d->is_active) {
                self::fail('designation', 'Choose an active designation (the owner designation can only be a main role).');
            }
            if ($d->code === $u->role) {
                self::fail('designation', "{$d->name} is already this person's main role.");
            }
            if (! empty($r['valid_from']) && ! empty($r['valid_to']) && $r['valid_to'] < $r['valid_from']) {
                self::fail('designation', 'The end date is before the start date.');
            }
            if (! $by->isOwner()) {
                foreach (self::grantsOf($d) as $p => $g) {
                    if ($g['effect'] === 'allow') {
                        self::canGrant($by, $p);
                    }
                }
            }
            UserDesignation::updateOrCreate(['user_id' => $u->id, 'designation_id' => $d->id], ['valid_from' => ($r['valid_from'] ?? null) ?: null, 'valid_to' => ($r['valid_to'] ?? null) ?: null, 'site_ids' => ! empty($r['site_ids']) ? array_map('intval', $r['site_ids']) : null, 'reason' => $reason, 'created_by' => $by->id]);
            $keep[] = $d->id;
        }
        UserDesignation::where('user_id', $u->id)->whereNotIn('designation_id', $keep ?: [0])->delete();
        AccessEngine::flush();
        $after = UserDesignation::where('user_id', $u->id)->with('designation')->get()->map(fn ($x) => ['code' => $x->designation->code, 'from' => $x->valid_from?->toDateString(), 'to' => $x->valid_to?->toDateString(), 'sites' => $x->site_ids])->all();
        Audit::record('perm.user_designations', 'user', $u->email, ['extra' => $before], ['extra' => $after], $reason);
    }

    /**
     * Give or refuse one permission to one person on top of their designations. effect null = back to inherited.
     * A critical Allow waits for a second person when the policy says so.
     *
     * @param  ?array<int>  $siteIds
     */
    public static function setOverride(User $by, User $u, string $perm, ?string $effect, string $reason, ?string $expires = null, ?array $siteIds = null, ?array $conditions = null): ?UserPermission
    {
        $reason = self::reason($reason);
        if (! AccessCatalogue::exists($perm)) {
            self::fail('permission', 'Unknown permission.');
        }
        if ($by->id === $u->id) {
            self::fail('permission', 'You cannot change your own access. Ask another administrator.');
        }
        if ($u->isOwner()) {
            self::fail('permission', 'Owners always have everything; a personal override changes nothing.');
        }
        $existing = UserPermission::where('user_id', $u->id)->where('permission', $perm)->first();
        if ($effect === null || $effect === '' || $effect === 'inherit') {
            if ($existing) {
                $existing->delete();
                AccessEngine::flush();
                Audit::record('perm.override_removed', 'user', $u->email, [$perm => $existing->effect], [$perm => 'inherit'], $reason);
            }

            return null;
        }
        if (! in_array($effect, ['allow', 'deny'], true)) {
            self::fail('permission', 'Choose Allow, Deny or Inherit.');
        }
        $pol = AccessEngine::policies();
        $exp = null;
        if ($expires) {
            $exp = Carbon::parse($expires)->endOfDay();
            if ($exp->isPast()) {
                self::fail('expires_at', 'The end date is in the past.');
            }
        }
        if ($effect === 'allow') {
            self::canGrant($by, $perm);
            if ($pol['max_override_days'] > 0 && (! $exp || $exp->gt(now()->addDays($pol['max_override_days'])->endOfDay()))) {
                self::fail('expires_at', "A personal Allow must end within {$pol['max_override_days']} days. Set an end date.");
            }
        }
        $pending = $effect === 'allow' && $pol['critical_approval'] && AccessCatalogue::isCritical($perm) && ! $by->isOwner();   // the Owner grants and approves without a second person
        $row = UserPermission::updateOrCreate(['user_id' => $u->id, 'permission' => $perm], [
            'effect' => $effect, 'status' => $pending ? 'pending' : 'active', 'reason' => $reason, 'expires_at' => $exp, 'site_ids' => $siteIds ? array_map('intval', $siteIds) : null,
            'conditions' => $conditions ?: null, 'created_by' => $by->id, 'decided_by' => $pending ? null : $by->id, 'decided_at' => $pending ? null : now(),
        ]);
        AccessEngine::flush();
        Audit::record($pending ? 'perm.override_requested' : 'perm.override_set', 'user', $u->email, $existing ? [$perm => $existing->effect] : null, [$perm => $effect, 'expires' => $exp?->toDateString(), 'sites' => $row->site_ids, 'conditions' => $conditions], $reason);

        return $row;
    }

    /** A second person decides a pending critical Allow. */
    public static function decide(User $by, UserPermission $o, bool $approve, string $reason): void
    {
        $reason = self::reason($reason);
        if ($o->status !== 'pending') {
            self::fail('permission', 'That request has already been decided.');
        }
        if ($o->created_by === $by->id && ! $by->isOwner()) {
            self::fail('permission', 'Someone other than the person who asked must decide this.');
        }
        if ($approve) {
            self::canGrant($by, $o->permission);
        }
        $o->update(['status' => $approve ? 'active' : 'rejected', 'decided_by' => $by->id, 'decided_at' => now()]);
        AccessEngine::flush();
        Audit::record($approve ? 'perm.override_approved' : 'perm.override_rejected', 'user', $o->user->email, null, [$o->permission => $o->effect], $reason);
    }

    // ---------------------------------------------------------------- copy and compare

    /** @return array{codes: list<string>, rows: list<array{code: string, label: string, a: string, b: string}>} */
    public static function compareDesignations(Designation $a, Designation $b): array
    {
        $ga = $a->is_protected ? collect(array_keys(AccessCatalogue::codes()))->mapWithKeys(fn ($c) => [$c => ['effect' => 'allow']])->all() : self::grantsOf($a);
        $gb = $b->is_protected ? collect(array_keys(AccessCatalogue::codes()))->mapWithKeys(fn ($c) => [$c => ['effect' => 'allow']])->all() : self::grantsOf($b);
        $rows = [];
        foreach (AccessCatalogue::codes() as $c => $label) {
            $x = $ga[$c]['effect'] ?? '—';
            $y = $gb[$c]['effect'] ?? '—';
            $rows[] = ['code' => $c, 'label' => $label, 'a' => $x, 'b' => $y, 'same' => $x === $y];
        }

        return ['rows' => $rows, 'differences' => count(array_filter($rows, fn ($r) => ! $r['same']))];
    }

    /** Copy A's grants onto B ("replace" makes B equal to A, "merge" only adds what B lacks). */
    public static function copyDesignation(User $by, Designation $from, Designation $to, string $mode, string $reason): Designation
    {
        $reason = self::reason($reason);
        if ($from->is_protected) {
            self::fail('designation', 'The owner designation cannot be used as a source: it has no individual grants.');
        }
        if ($from->id === $to->id) {
            self::fail('designation', 'Choose two different designations.');
        }
        $new = $mode === 'merge' ? self::grantsOf($to) + self::grantsOf($from) : self::grantsOf($from);

        return self::saveDesignation($by, $to, $to->name, $to->description, $new, $to->version, "Copied from {$from->name} ({$mode}): {$reason}");
    }

    /** Make person B's extra designations and personal overrides match person A's (their main role stays as it is). */
    public static function copyUserAccess(User $by, User $from, User $to, string $reason): void
    {
        $reason = self::reason($reason);
        if ($from->id === $to->id) {
            self::fail('user', 'Choose two different people.');
        }
        $rows = UserDesignation::where('user_id', $from->id)->get()->map(fn ($x) => ['designation_id' => $x->designation_id, 'valid_from' => $x->valid_from?->toDateString(), 'valid_to' => $x->valid_to?->toDateString(), 'site_ids' => $x->site_ids])->all();
        $rows = array_values(array_filter($rows, fn ($r) => Designation::whereKey($r['designation_id'])->value('code') !== $to->role));
        DB::transaction(function () use ($by, $from, $to, $rows, $reason) {
            self::setUserDesignations($by, $to, $rows, "Copied from {$from->name}: {$reason}");
            UserPermission::where('user_id', $to->id)->delete();
            foreach (UserPermission::where('user_id', $from->id)->where('status', 'active')->get() as $o) {
                self::setOverride($by, $to, $o->permission, $o->effect, "Copied from {$from->name}: {$reason}", $o->expires_at?->toDateString() ?: ($o->effect === 'allow' ? now()->addDays(max(1, AccessEngine::policies()['max_override_days'] ?: 30))->toDateString() : null), $o->site_ids, $o->conditions);
            }
        });
    }

    // ---------------------------------------------------------------- policies

    /** @param list<string> $deny */
    public static function savePolicies(User $by, array $deny, array $ownerOnly, int $maxDays, bool $criticalApproval, string $reason): void
    {
        $reason = self::reason($reason);
        if ($maxDays < 0 || $maxDays > 3650) {
            self::fail('max_override_days', 'Use a number of days between 0 (no limit) and 3650.');
        }
        $clean = fn (array $l) => array_values(array_filter(array_unique($l), fn ($c) => AccessCatalogue::exists((string) $c) && $c !== 'access.manage'));
        $before = AccessEngine::policies();
        $after = ['deny' => $clean($deny), 'owner_only' => $clean($ownerOnly), 'max_override_days' => $maxDays, 'critical_approval' => $criticalApproval];
        Setting::put('access.policies', $after);
        AccessEngine::flush();
        Audit::record('perm.policies_changed', 'access_policy', 'access.policies', $before, $after, $reason);
    }

    // ---------------------------------------------------------------- reviews

    public static function startReview(User $by, string $name): AccessReview
    {
        $name = trim($name);
        if ($name === '') {
            self::fail('name', 'Name the review, e.g. "Q4 access review".');
        }
        $r = AccessReview::create(['name' => mb_substr($name, 0, 120), 'status' => 'open', 'created_by' => $by->id]);
        foreach (User::where('is_active', true)->where('bo_access', true)->where('email', '!=', \App\Services\SupportAccess::EMAIL)->get() as $u) {
            AccessReviewItem::create(['access_review_id' => $r->id, 'user_id' => $u->id, 'snapshot' => self::snapshot($u)]);
        }
        Audit::record('perm.review_started', 'access_review', $r->id, null, ['name' => $r->name, 'people' => $r->items()->count()]);

        return $r;
    }

    /** @return array<string, mixed> */
    public static function snapshot(User $u): array
    {
        return ['role' => $u->role, 'extra' => UserDesignation::where('user_id', $u->id)->with('designation')->get()->map(fn ($x) => $x->designation->code)->all(),
            'overrides' => UserPermission::where('user_id', $u->id)->get()->map(fn ($o) => $o->permission.':'.$o->effect.($o->status !== 'active' ? ':'.$o->status : ''))->all(),
            'permissions' => count(AccessEngine::effective($u)), 'critical' => array_values(array_filter(AccessEngine::effective($u), fn ($c) => AccessCatalogue::isCritical($c))), 'all_sites' => (bool) $u->all_sites, 'sites' => $u->sites()->pluck('name')->all()];
    }

    public static function decideItem(User $by, AccessReviewItem $item, string $decision, ?string $note): void
    {
        if ($item->review()->first()?->status !== 'open') {
            self::fail('decision', 'This review is closed.');
        }
        if (! in_array($decision, ['keep', 'revoke'], true)) {
            self::fail('decision', 'Choose keep or revoke.');
        }
        if ($decision === 'revoke') {
            self::fail('decision', 'Use the revoke action so the access is actually removed.');
        }
        $item->update(['decision' => $decision, 'note' => $note ? mb_substr($note, 0, 255) : null, 'decided_by' => $by->id, 'decided_at' => now()]);
        Audit::record('perm.review_kept', 'user', $item->user->email, null, ['review' => $item->access_review_id], $note);
    }

    /** Revoke in a review: the person loses Back Office sign-in (never the last owner, never yourself). */
    public static function revokeItem(User $by, AccessReviewItem $item, ?string $note): void
    {
        if ($item->review->status !== 'open') {
            self::fail('decision', 'This review is closed.');
        }
        $u = $item->user;
        if ($u->id === $by->id) {
            self::fail('decision', 'You cannot revoke your own access.');
        }
        if ($u->isOwner() && User::where('role', $u->role)->where('is_active', true)->where('bo_access', true)->where('id', '!=', $u->id)->doesntExist()) {
            self::fail('decision', 'That is the last owner who can sign in. Add another owner first.');
        }
        $u->update(['bo_access' => false]);
        $item->update(['decision' => 'revoke', 'note' => $note ? mb_substr($note, 0, 255) : null, 'decided_by' => $by->id, 'decided_at' => now()]);
        AccessEngine::flush();
        Audit::record('perm.review_revoked', 'user', $u->email, ['bo_access' => true], ['bo_access' => false], $note ?: 'Revoked in access review');
    }

    public static function closeReview(User $by, AccessReview $r): void
    {
        if ($r->status !== 'open') {
            self::fail('review', 'Already closed.');
        }
        $left = $r->items()->where('decision', 'pending')->count();
        if ($left > 0) {
            self::fail('review', "{$left} ".Str::plural('person', $left).' still need a decision (keep or revoke).');
        }
        $r->update(['status' => 'closed', 'closed_at' => now()]);
        Audit::record('perm.review_closed', 'access_review', $r->id, null, ['kept' => $r->items()->where('decision', 'keep')->count(), 'revoked' => $r->items()->where('decision', 'revoke')->count()]);
    }
}
