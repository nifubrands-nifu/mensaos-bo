<?php

namespace App\Http\Controllers;

use App\Models\ConfigEntry;
use App\Models\HouseEntry;
use App\Models\Site;
use App\Services\ConfigService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** House accounts: who owes what, from the charges and repayments the POS sends. Accounts themselves are set up under Sale Manager. */
class HouseController extends Controller
{
    private function entries(Request $r)
    {
        $ids = $r->user()->siteIds();

        return HouseEntry::query()->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))
            ->when($r->query('site_id') && $r->user()->canSeeSite((int) $r->query('site_id')), fn ($q) => $q->where('site_id', (int) $r->query('site_id')));
    }

    public function index(Request $r)
    {
        $sums = $this->entries($r)->selectRaw("account_code, case when account_code is null then account_name end uname, case when account_code is null then kind end ukind, sum(case when type = 'charge' then amount_cents else 0 end) charged, sum(case when type = 'repayment' then amount_cents else 0 end) repaid, max(occurred_at) last_at")
            ->groupByRaw('account_code, case when account_code is null then account_name end, case when account_code is null then kind end')->get();
        $linked = $sums->whereNotNull('account_code')->keyBy('account_code');
        $accounts = ConfigEntry::where('entity', 'house_account')->orderByDesc('is_active')->orderBy('name')->get()->map(function ($a) use ($linked) {
            $s = $linked[$a->code] ?? null;

            return ['code' => $a->code, 'name' => $a->name, 'kind' => $a->data['kind'] ?? 'other', 'employee' => $a->data['employee'] ?? null, 'limit' => $a->data['debt_limit'] ?? null, 'active' => $a->is_active,
                'charged' => (int) ($s->charged ?? 0), 'repaid' => (int) ($s->repaid ?? 0), 'last' => $s->last_at ?? null, 'unlinked' => false];
        });
        $unlinked = $sums->whereNull('account_code')->map(fn ($s) => ['code' => null, 'name' => $s->uname ?: '(unnamed)', 'kind' => $s->ukind ?: 'other', 'employee' => null, 'limit' => null, 'active' => true,
            'charged' => (int) $s->charged, 'repaid' => (int) $s->repaid, 'last' => $s->last_at, 'unlinked' => true]);
        $kind = $r->query('kind');
        $all = $accounts->concat($unlinked)->when($kind, fn ($c) => $c->where('kind', $kind))->values();

        return view('house.index', ['rows' => $all, 'kind' => $kind, 'siteId' => $r->query('site_id'), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(),
            'canEdit' => $r->user()->allows('config.edit')]);
    }

    public function statement(Request $r)
    {
        $code = $r->query('code');
        $name = $r->query('name');
        $q = $this->entries($r)->when($code, fn ($q) => $q->where('account_code', $code), fn ($q) => $q->whereNull('account_code')->where('account_name', $name));
        $title = $code ? (ConfigEntry::where('entity', 'house_account')->where('code', $code)->value('name') ?? $code) : $name;
        $entries = (clone $q)->orderBy('occurred_at')->orderBy('id')->get();
        $run = 0;
        $entries->each(function ($e) use (&$run) {
            $run += $e->type === 'charge' ? $e->amount_cents : -$e->amount_cents;
            $e->running = $run;
        });

        return view('house.statement', ['title' => $title, 'entries' => $entries->reverse()->values(), 'sites' => Site::pluck('code', 'id'), 'balance' => $run]);
    }

    /** One Staff to pay account per employee ticked, skipping employees who already have one. */
    public function bulkStaff(Request $r, ConfigService $config)
    {
        $people = \App\Models\Employee::whereIn('number', array_map('strval', (array) $r->input('employees', [])))->whereNotIn('status', ['left'])->get();   // a suspended employee gets an account that starts switched off
        $made = 0;
        $skipped = [];
        foreach ($people as $e) {
            $code = 'STAFF-'.strtoupper($e->number);
            try {
                $config->save($r->user(), 'house_account', null, ['code' => $code, 'name' => $e->display_name, 'kind' => 'staff', 'employee' => strtoupper($e->number), 'site_ids' => (array) $r->input('site_ids', [])]);
                $made++;
            } catch (ValidationException|ApiError) {
                $skipped[] = $e->display_name;
            }
        }

        return back()->with('ok', "Created $made staff account".($made === 1 ? '' : 's').($skipped ? '. Skipped (already have one, or not allowed): '.implode(', ', array_slice($skipped, 0, 10)) : '').'. They reach the POS once a package is approved and published.');
    }

    /** Switch an account off or back on from this page. Balances stay; a retired account just stops being offered on the till. */
    public function toggle(Request $r, ConfigService $config, string $code)
    {
        $a = ConfigEntry::where('entity', 'house_account')->where('code', $code)->firstOrFail();
        try {
            $a = $config->toggle($r->user(), $a, $r->input('reason'));
            if ($a->is_active && isset($a->data['auto_disabled'])) {
                $d = array_diff_key($a->data, ['auto_disabled' => 1]);
                $a->update(['data' => $d]);
            }
        } catch (ApiError $x) {
            return back()->withErrors(['form' => $x->getMessage()]);
        }

        return back()->with('ok', $a->name.($a->is_active ? ' is switched on.' : ' is switched off.').' The till changes after the next published configuration.');
    }
}
