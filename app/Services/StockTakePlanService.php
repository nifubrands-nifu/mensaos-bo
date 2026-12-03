<?php

namespace App\Services;

use App\Models\Site;
use App\Models\StockCount;
use App\Models\StockTakeRule;
use App\Models\Storage;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock taking is set up before anyone counts: for each site and shift, how many counts are required and who is responsible for them.
 * The stock app only starts a count against a shift that allows it to this person, now, and counts how many have been done.
 */
class StockTakePlanService
{
    /** Minutes after a shift ends during which a count may still be started. */
    public const GRACE = 30;

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function time(mixed $v, string $field): string
    {
        $v = trim((string) $v);
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
            $this->fail($field, 'Use a time like 06:00.');
        }

        return $v;
    }

    /** @param array<string, mixed> $in */
    public function save(User $by, ?StockTakeRule $rule, array $in): StockTakeRule
    {
        if (! $by->allows('stock.policy')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $site = Site::find((int) ($in['site_id'] ?? 0)) ?? $this->fail('site_id', 'Choose a site.');
        if (! $by->canSeeSite($site->id)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $this->fail('name', 'Name the shift (up to 80 characters), for example Closing.');
        }
        $start = $this->time($in['starts_at'] ?? '', 'starts_at');
        $end = $this->time($in['ends_at'] ?? '', 'ends_at');
        if ($start === $end) {
            $this->fail('ends_at', 'A shift cannot start and end at the same time.');
        }
        $takes = (int) ($in['takes'] ?? 0);
        if ($takes < 1 || $takes > 10) {
            $this->fail('takes', 'Between 1 and 10 counts per shift.');
        }
        $days = collect((array) ($in['days'] ?? []))->map(fn ($d) => (int) $d)->filter(fn ($d) => $d >= 1 && $d <= 7)->unique()->sort()->values();
        if ($days->isEmpty()) {
            $this->fail('days', 'Choose at least one day.');
        }
        $storageId = ($in['storage_id'] ?? '') === '' ? null : (int) $in['storage_id'];
        if ($storageId && ! Storage::where('id', $storageId)->where('site_id', $site->id)->where('is_active', true)->exists()) {
            $this->fail('storage_id', 'Choose one of this site\'s active storages, or leave it blank to count the whole site.');
        }
        $users = collect((array) ($in['user_ids'] ?? []))->map(fn ($i) => (int) $i)->filter()->unique()->values();
        if ($users->isEmpty()) {
            $this->fail('user_ids', 'Choose at least one person who is responsible.');
        }
        $ok = User::whereIn('id', $users)->where('is_active', true)->get()->filter(fn (User $u) => $u->allows('stock.adjust') && $u->canSeeSite($site->id));
        if ($ok->count() !== $users->count()) {
            $this->fail('user_ids', 'Everyone responsible must be an active user who can count stock at this site.');
        }

        return DB::transaction(function () use ($by, $rule, $site, $name, $start, $end, $days, $takes, $storageId, $users, $in) {
            $data = ['site_id' => $site->id, 'name' => $name, 'storage_id' => $storageId, 'starts_at' => $start, 'ends_at' => $end, 'days' => $days->implode(','), 'takes' => $takes,
                'notes' => ($in['notes'] ?? '') === '' ? null : mb_substr(trim((string) $in['notes']), 0, 255), 'is_active' => array_key_exists('is_active', $in) ? (bool) $in['is_active'] : true];
            $before = $rule?->toArray();
            $rule = $rule ? tap($rule)->update($data) : StockTakeRule::create($data + ['created_by' => $by->id]);
            $rule->users()->sync($users->all());
            Audit::record($before ? 'count.plan.update' : 'count.plan.create', 'stock_take_rule', $rule->id, $before, $data + ['user_ids' => $users->all()], null, $site->id);

            return $rule;
        });
    }

    public function setActive(User $by, StockTakeRule $rule, bool $on): StockTakeRule
    {
        if (! $by->allows('stock.policy') || ! $by->canSeeSite($rule->site_id)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $rule->update(['is_active' => $on]);
        Audit::record('count.plan.'.($on ? 'on' : 'off'), 'stock_take_rule', $rule->id, null, null, null, $rule->site_id);

        return $rule;
    }

    public function delete(User $by, StockTakeRule $rule): void
    {
        if (! $by->allows('stock.policy') || ! $by->canSeeSite($rule->site_id)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if (StockCount::where('stock_take_rule_id', $rule->id)->exists()) {
            throw new ApiError('Counts have been done against this shift, so it cannot be deleted. Switch it off instead.', 'IN_USE', 409);
        }
        Audit::record('count.plan.delete', 'stock_take_rule', $rule->id, $rule->toArray(), null, null, $rule->site_id);
        $rule->delete();
    }

    /**
     * Which shift a moment falls in, as [shift date, window start, window end] in site-local time, or null.
     * A shift that runs past midnight belongs to the day it started; a count may start up to GRACE minutes after it ends.
     *
     * @return array{date: string, start: Carbon, end: Carbon}|null
     */
    public function window(StockTakeRule $rule, Site $site, ?Carbon $now = null): ?array
    {
        $tz = $site->timezone ?: 'UTC';
        $now = ($now ?? now())->copy()->setTimezone($tz);
        foreach ([0, -1] as $back) {
            $day = $now->copy()->addDays($back)->startOfDay();
            if (! in_array((int) $day->isoWeekday(), $rule->dayList(), true)) {
                continue;
            }
            $start = $day->copy()->setTimeFromTimeString($rule->starts_at);
            $end = $day->copy()->setTimeFromTimeString($rule->ends_at);
            if ($end->lessThanOrEqualTo($start)) {
                $end->addDay();
            }
            if ($now->greaterThanOrEqualTo($start) && $now->lessThanOrEqualTo($end->copy()->addMinutes(self::GRACE))) {
                return ['date' => $day->toDateString(), 'start' => $start, 'end' => $end];
            }
        }

        return null;
    }

    /** @return array{done: int, open: int} counts against a shift on a date (done = submitted or approved) */
    public function progress(StockTakeRule $rule, string $date): array
    {
        $c = StockCount::where('stock_take_rule_id', $rule->id)->where('take_date', $date)->whereNotIn('status', ['cancelled'])->pluck('status');

        return ['done' => $c->filter(fn ($s) => in_array($s, ['submitted', 'approved'], true))->count(), 'open' => $c->where('status', 'open')->count()];
    }

    /**
     * What the stock app shows a person: every shift they are responsible for at their sites, whether it is running now and how far it is.
     *
     * @return list<array<string, mixed>>
     */
    public function forUser(User $u, ?Carbon $now = null): array
    {
        $ids = $u->siteIds();
        $rules = StockTakeRule::with('users:id,name')->where('is_active', true)->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))
            ->whereHas('users', fn ($q) => $q->where('users.id', $u->id))->orderBy('site_id')->orderBy('starts_at')->get();
        $sites = Site::pluck('name', 'id');
        $siteRows = Site::whereIn('id', $rules->pluck('site_id'))->get()->keyBy('id');
        $storages = Storage::pluck('name', 'id');
        $out = [];
        foreach ($rules as $r) {
            $site = $siteRows[$r->site_id];
            $w = $this->window($r, $site, $now);
            $p = $w ? $this->progress($r, $w['date']) : ['done' => 0, 'open' => 0];
            $openCount = $w ? StockCount::where('stock_take_rule_id', $r->id)->where('take_date', $w['date'])->where('status', 'open')->orderByDesc('id')->first() : null;
            $out[] = ['id' => $r->id, 'site_id' => $r->site_id, 'site' => $sites[$r->site_id] ?? '', 'name' => $r->name, 'storage' => $r->storage_id ? ($storages[$r->storage_id] ?? null) : null,
                'starts_at' => $r->starts_at, 'ends_at' => $r->ends_at, 'days' => $r->dayList(), 'takes' => $r->takes, 'running' => $w !== null, 'date' => $w['date'] ?? null,
                'done' => $p['done'], 'open' => $p['open'], 'open_count_id' => $openCount?->id, 'can_start' => $w !== null && $p['open'] === 0 && $p['done'] < $r->takes,
                'team' => $r->users->pluck('name')->values()];
        }

        return $out;
    }

    /** The shift a person may start a count against right now, or the reason they may not. */
    public function authorise(User $u, int $ruleId, int $siteId, ?Carbon $now = null): array
    {
        $r = StockTakeRule::find($ruleId);
        if (! $r || ! $r->is_active || $r->site_id !== $siteId) {
            throw new ApiError('That stock take is not set up. Ask a manager to set it up in the Back Office first.', 'NOT_PLANNED', 422);
        }
        if (! $r->users()->where('users.id', $u->id)->exists()) {
            throw new ApiError('You are not one of the people responsible for the '.$r->name.' count.', 'NOT_RESPONSIBLE', 403);
        }
        $site = Site::findOrFail($siteId);
        $w = $this->window($r, $site, $now);
        if (! $w) {
            throw new ApiError('The '.$r->name.' count can be started from '.$r->starts_at.' to '.$r->ends_at.' on its days.', 'OUTSIDE_SHIFT', 422);
        }
        $p = $this->progress($r, $w['date']);
        if ($p['open'] > 0) {
            throw new ApiError('A '.$r->name.' count is already open. Finish it first.', 'COUNT_IN_PROGRESS', 409);
        }
        if ($p['done'] >= $r->takes) {
            throw new ApiError('All '.$r->takes.' count'.($r->takes === 1 ? '' : 's').' for this '.$r->name.' shift are done.', 'TAKES_DONE', 422);
        }

        return ['rule' => $r, 'date' => $w['date'], 'take' => $p['done'] + 1];
    }

    /**
     * Today's compliance for the Back Office and the owner app: every active shift that is running or has run today, with done against required.
     *
     * @return list<array<string, mixed>>
     */
    public function compliance(User $u, ?string $date = null): array
    {
        $ids = $u->siteIds();
        $sites = Site::where('is_active', true)->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->get()->keyBy('id');
        $out = [];
        foreach (StockTakeRule::with('users:id,name')->where('is_active', true)->whereIn('site_id', $sites->keys())->orderBy('site_id')->orderBy('starts_at')->get() as $r) {
            $site = $sites[$r->site_id];
            $local = now()->setTimezone($site->timezone ?: 'UTC');
            $d = $date ?: $local->toDateString();
            if (! in_array((int) Carbon::parse($d)->isoWeekday(), $r->dayList(), true)) {
                continue;
            }
            $start = Carbon::parse($d.' '.$r->starts_at, $site->timezone ?: 'UTC');
            $end = Carbon::parse($d.' '.$r->ends_at, $site->timezone ?: 'UTC');
            if ($end->lessThanOrEqualTo($start)) {
                $end->addDay();
            }
            $p = $this->progress($r, $d);
            $state = $p['done'] >= $r->takes ? 'complete' : ($local->lt($start) ? 'upcoming' : ($local->lte($end->copy()->addMinutes(self::GRACE)) ? 'running' : 'missed'));
            $out[] = ['id' => $r->id, 'site_id' => $r->site_id, 'site' => $site->name, 'name' => $r->name, 'starts_at' => $r->starts_at, 'ends_at' => $r->ends_at, 'takes' => $r->takes,
                'done' => $p['done'], 'open' => $p['open'], 'state' => $state, 'team' => $r->users->pluck('name')->values()->all()];
        }

        return $out;
    }
}
