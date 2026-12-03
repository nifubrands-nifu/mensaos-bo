<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Dimension;
use App\Models\JournalLine;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;

/**
 * The analytical dimensions every journal line can carry: company, branch (the line's site), outlet, department (from HR), cost centre, revenue centre,
 * project, business segment and sales channel, plus supplier, employee and product category. System postings fill in company, outlet and (for sales)
 * revenue centre by themselves; manual journals choose them line by line.
 */
class DimensionService
{
    public const KINDS = ['company' => 'Company', 'outlet' => 'Outlet', 'cost_centre' => 'Cost centre', 'revenue_centre' => 'Revenue centre', 'project' => 'Project', 'segment' => 'Business segment', 'channel' => 'Sales channel'];
    /** The sales account keys and the revenue centre each belongs to. */
    public const REVENUE_CENTRES = ['food_sales' => ['FOOD', 'Food'], 'beverage_sales' => ['BEV', 'Beverage'], 'alcohol_sales' => ['BAR', 'Bar and alcohol'], 'other_sales' => ['OTHER', 'Other sales'], 'service_charge_income' => ['SVC', 'Service charge']];

    /** @var array<string, int|null> */
    private array $cache = [];

    private function ensure(string $kind, string $code, string $name, ?int $siteId = null): int
    {
        return $this->cache["$kind|$code"] ??= (int) (Dimension::where('kind', $kind)->where('code', $code)->value('id')
            ?? Dimension::create(['kind' => $kind, 'code' => $code, 'name' => $name, 'site_id' => $siteId, 'is_active' => true])->id);
    }

    public function company(): int
    {
        $id = (int) Setting::get('default_company_id');
        if ($id && Dimension::where('kind', 'company')->where('id', $id)->exists()) {
            return $id;
        }

        return $this->cache['company'] ??= (int) (Dimension::where('kind', 'company')->where('is_active', true)->orderBy('id')->value('id') ?? $this->ensure('company', 'MAIN', 'Main company'));
    }

    public function outletFor(?int $siteId): ?int
    {
        if (! $siteId) {
            return null;
        }
        $own = $this->cache["site-outlet|$siteId"] ??= (int) Dimension::where('kind', 'outlet')->where('site_id', $siteId)->where('is_active', true)->orderBy('id')->value('id');

        return $own ?: $this->ensure('outlet', 'S'.$siteId, (string) (Site::whereKey($siteId)->value('name') ?: 'Site '.$siteId), $siteId);
    }

    public function revenueCentre(string $accountKey): ?int
    {
        $rc = self::REVENUE_CENTRES[$accountKey] ?? null;

        return $rc ? $this->ensure('revenue_centre', $rc[0], $rc[1]) : null;
    }

    /** What a system line gets without anyone choosing: company, and the branch's outlet. @return array<string, int> */
    public function defaults(?int $siteId): array
    {
        return array_filter(['company_id' => $this->company(), 'outlet_id' => $this->outletFor($siteId)]);
    }

    /** Clean the dimension fields of one input line (names as typed on the form or column names). @return array<string, mixed> */
    public function clean(array $l): array
    {
        $out = [];
        foreach (array_keys(JournalLine::DIMENSIONS) as $col) {
            $short = preg_replace('/_id$/', '', $col);
            $v = $l[$col] ?? $l[$short] ?? $l['dims'][$col] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            if ($col === 'category') {
                $out[$col] = mb_substr(trim((string) $v), 0, 60);

                continue;
            }
            if (! ctype_digit((string) $v) || (int) $v < 1) {
                throw ValidationException::withMessages(['lines' => 'A dimension on a line is not valid.']);
            }
            $out[$col] = (int) $v;
        }
        $kinds = ['company_id' => 'company', 'outlet_id' => 'outlet', 'cost_centre_id' => 'cost_centre', 'revenue_centre_id' => 'revenue_centre', 'project_id' => 'project', 'segment_id' => 'segment', 'channel_id' => 'channel'];
        foreach ($kinds as $col => $kind) {
            if (isset($out[$col]) && ! Dimension::where('id', $out[$col])->where('kind', $kind)->exists()) {
                throw ValidationException::withMessages(['lines' => 'Choose a '.strtolower(self::KINDS[$kind]).' from the list.']);
            }
        }
        if (isset($out['department_id']) && ! Department::whereKey($out['department_id'])->exists()) {
            throw ValidationException::withMessages(['lines' => 'Choose a department from the list.']);
        }

        return $out;
    }

    /** id => name for a dimension, for forms and reports. @return array<int, string> */
    public static function names(string $kind): array
    {
        if ($kind === 'department') {
            return Department::orderBy('name')->pluck('name', 'id')->all();
        }

        return Dimension::where('kind', $kind)->orderBy('name')->get()->mapWithKeys(fn ($d) => [$d->id => $d->code.' · '.$d->name])->all();
    }

    public function save(User $by, ?Dimension $d, array $in): Dimension
    {
        if (! $by->allows('accounting.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $kind = (string) ($in['kind'] ?? $d?->kind);
        if (! isset(self::KINDS[$kind])) {
            throw ValidationException::withMessages(['kind' => 'Choose what you are adding.']);
        }
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        $name = trim((string) ($in['name'] ?? ''));
        if (! preg_match('/^[A-Z0-9._-]{1,30}$/', $code)) {
            throw ValidationException::withMessages(['code' => 'Use a short code of letters, digits, dot, dash or underscore.']);
        }
        if ($name === '' || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => 'Give it a name.']);
        }
        if (Dimension::where('kind', $kind)->where('code', $code)->when($d, fn ($q) => $q->where('id', '!=', $d->id))->exists()) {
            throw ValidationException::withMessages(['code' => 'That code is already used.']);
        }
        $site = ($in['site_id'] ?? '') === '' ? null : (int) $in['site_id'];
        if ($site && ! $by->canSeeSite($site)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        $before = $d?->only(['kind', 'code', 'name', 'site_id', 'is_active']);
        $data = ['kind' => $kind, 'code' => $code, 'name' => $name, 'site_id' => $site, 'is_active' => (bool) ($in['is_active'] ?? true)];
        $d = $d ? tap($d)->update($data) : Dimension::create($data);
        $this->cache = [];
        Audit::record($before ? 'dimension.update' : 'dimension.create', 'dimension', $d->id, $before, $data);

        return $d;
    }
}
