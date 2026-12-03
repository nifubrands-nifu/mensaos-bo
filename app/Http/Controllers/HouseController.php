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

    /** One Staff to pay account per name pasted, skipping employees who already have one. */
    public function bulkStaff(Request $r, ConfigService $config)
    {
        $names = collect(preg_split('/\R/', (string) $r->input('names')))->map(fn ($n) => trim($n))->filter()->unique(fn ($n) => mb_strtolower($n))->take(300);
        $made = 0;
        $skipped = [];
        foreach ($names as $n) {
            $code = 'STAFF-'.strtoupper(substr(preg_replace('/[^A-Za-z0-9]+/', '-', $n), 0, 28)).'-'.strtoupper(substr(sha1(mb_strtolower($n)), 0, 4));
            try {
                $config->save($r->user(), 'house_account', null, ['code' => $code, 'name' => $n, 'kind' => 'staff', 'employee' => $n, 'site_ids' => (array) $r->input('site_ids', [])]);
                $made++;
            } catch (ValidationException|ApiError) {
                $skipped[] = $n;
            }
        }

        return back()->with('ok', "Created $made staff account".($made === 1 ? '' : 's').($skipped ? '. Skipped (already have one, or not allowed): '.implode(', ', array_slice($skipped, 0, 10)) : '').'. They reach the POS once a package is published.');
    }
}
