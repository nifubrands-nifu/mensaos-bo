<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Customer;
use App\Services\Audit;
use App\Services\WalletService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Money wallets: programs, accounts, top-ups and corrections, holds, and the exceptions an offline till can leave behind. */
class LoyaltyWalletController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly WalletService $w) {}

    public function programs()
    {
        $rows = DB::table('wallet_programs')->orderByRaw("status = 'active' desc")->orderBy('name')->get()->map(function ($p) {
            $p->accounts = DB::table('wallet_accounts')->where('program_id', $p->id)->count();
            $p->liability = (int) DB::table('wallet_ledger')->join('wallet_accounts', 'wallet_accounts.id', '=', 'wallet_ledger.account_id')->where('wallet_accounts.program_id', $p->id)->sum('amount_cents');

            return $p;
        });

        return view('loyalty.wallet_programs', ['programs' => $rows, 'can' => request()->user()->allows('loyalty.manage'), 'chains' => DB::table('loyalty_chains')->pluck('name', 'id'), 'sites' => \App\Models\Site::visibleTo(request()->user())->orderBy('name')->get()]);
    }

    public function programSave(Request $r)
    {
        $in = $r->validate(['id' => ['nullable', 'integer'], 'code' => ['required', 'regex:/^[A-Za-z0-9_-]{2,30}$/'], 'name' => ['required', 'string', 'max:100'], 'type' => ['required', 'in:deposit,limit'], 'currency' => ['required', 'string', 'size:3'],
            'allowance' => ['nullable', 'numeric', 'min:0'], 'period' => ['nullable', 'in:daily,weekly,monthly'], 'min_topup' => ['nullable', 'numeric', 'min:0'], 'max_balance' => ['nullable', 'numeric', 'min:0'], 'bonus_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'offline_mode' => ['required', 'in:none,cached,fixed,unlimited'], 'offline_max' => ['nullable', 'numeric', 'min:0'], 'grace_hours' => ['nullable', 'integer', 'min:1', 'max:720'], 'per_order_cap' => ['nullable', 'numeric', 'min:0'],
            'chain_id' => ['nullable', 'integer'], 'skus' => ['nullable', 'string', 'max:1000'], 'categories' => ['nullable', 'string', 'max:1000'], 'windows_from' => ['nullable', 'regex:/^\d{2}:\d{2}$/'], 'windows_to' => ['nullable', 'regex:/^\d{2}:\d{2}$/']]);

        return $this->guard(function () use ($r, $in) {
            $r->user()->allows('loyalty.manage') || throw new ApiError('You may not change wallet programs.', 'FORBIDDEN', 403);
            $c = fn ($v) => (int) round((float) ($v ?? 0) * 100);
            $list = fn ($v) => array_values(array_filter(array_map('trim', explode(',', (string) $v))));
            $in['type'] === 'limit' && ($c($in['allowance'] ?? 0) <= 0 || empty($in['period'])) && throw new ApiError('A limit program needs an allowance and a period.', 'VALIDATION_FAILED', 422);
            $in['offline_mode'] === 'fixed' && $c($in['offline_max'] ?? 0) <= 0 && throw new ApiError('Fixed offline spending needs a maximum.', 'VALIDATION_FAILED', 422);
            $el = ['skus' => array_map('strtoupper', $list($in['skus'] ?? '')), 'categories' => $list($in['categories'] ?? '')];
            ! empty($in['windows_from']) && ! empty($in['windows_to']) && $el['windows'] = [['days' => [1, 2, 3, 4, 5, 6, 7], 'from' => $in['windows_from'], 'to' => $in['windows_to']]];
            $f = ['code' => strtoupper($in['code']), 'name' => $in['name'], 'type' => $in['type'], 'currency' => strtoupper($in['currency']), 'allowance_cents' => $in['type'] === 'limit' ? $c($in['allowance'] ?? 0) : 0, 'period' => $in['type'] === 'limit' ? $in['period'] : null,
                'carry' => $r->boolean('carry'), 'min_topup_cents' => $c($in['min_topup'] ?? 0), 'max_balance_cents' => ! empty($in['max_balance']) ? $c($in['max_balance']) : null, 'topup_bonus_percent' => (float) ($in['bonus_percent'] ?? 0),
                'offline_mode' => $in['offline_mode'], 'offline_max_cents' => ! empty($in['offline_max']) ? $c($in['offline_max']) : null, 'offline_grace_hours' => (int) ($in['grace_hours'] ?? 24), 'per_order_cap_cents' => ! empty($in['per_order_cap']) ? $c($in['per_order_cap']) : null,
                'chain_id' => $in['chain_id'] ?: null, 'site_ids' => $r->filled('site_ids') ? json_encode(array_map('intval', (array) $r->input('site_ids'))) : null, 'eligible' => ($el['skus'] || $el['categories'] || isset($el['windows'])) ? json_encode($el) : null,
                'allow_hold' => $r->boolean('allow_hold'), 'updated_at' => now()];
            if (! empty($in['id'])) {
                $old = DB::table('wallet_programs')->find($in['id']) ?: throw new ApiError('Program not found.', 'NOT_FOUND', 404);
                // The kind and currency of a program with money in it never change: the ledger would stop meaning what it said.
                if (DB::table('wallet_accounts')->where('program_id', $old->id)->exists() && ($old->type !== $f['type'] || $old->currency !== $f['currency'])) {
                    throw new ApiError('A program that already has accounts keeps its kind and currency.', 'VALIDATION_FAILED', 422);
                }
                DB::table('wallet_programs')->where('id', $old->id)->update($f + ['version' => $old->version + 1]);
                Audit::record('wallet.program.save', 'wallet_program', $old->id, null, ['code' => $f['code']], null, null, $r->user()->id);
            } else {
                DB::table('wallet_programs')->where('code', $f['code'])->exists() && throw new ApiError('That code is already used.', 'DUPLICATE', 409);
                $id = DB::table('wallet_programs')->insertGetId($f + ['status' => 'active', 'version' => 1, 'created_by' => $r->user()->id, 'created_at' => now()]);
                Audit::record('wallet.program.create', 'wallet_program', $id, null, ['code' => $f['code']], null, null, $r->user()->id);
            }

            return back()->with('ok', 'Saved '.$f['code'].'.');
        });
    }

    public function programStatus(Request $r, int $id)
    {
        return $this->guard(function () use ($r, $id) {
            $r->user()->allows('loyalty.manage') || throw new ApiError('You may not change wallet programs.', 'FORBIDDEN', 403);
            $to = (string) $r->input('status');
            in_array($to, ['active', 'paused', 'archived'], true) || throw new ApiError('Unknown status.', 'VALIDATION_FAILED', 422);
            DB::table('wallet_programs')->where('id', $id)->update(['status' => $to, 'updated_at' => now()]);
            Audit::record('wallet.program.status', 'wallet_program', $id, null, ['status' => $to], null, null, $r->user()->id);

            return back()->with('ok', 'Program is now '.$to.'.');
        });
    }

    public function accounts(Request $r)
    {
        $q = DB::table('wallet_accounts as a')->join('wallet_programs as p', 'p.id', '=', 'a.program_id')->join('customers as c', 'c.id', '=', 'a.customer_id')
            ->when($r->filled('program'), fn ($x) => $x->where('p.code', $r->query('program')))->when($r->filled('q'), fn ($x) => $x->where(fn ($y) => $y->where('c.display_name', 'like', '%'.$r->query('q').'%')->orWhere('c.number', $r->query('q'))))
            ->orderByDesc('a.id')->limit(200)->get(['a.id', 'a.status', 'p.code as program', 'p.name as program_name', 'p.currency', 'c.display_name', 'c.number']);
        foreach ($q as $a) {
            $a->balance = $this->w->balance($a->id);
            $a->held = $this->w->held($a->id);
        }

        return view('loyalty.wallet_accounts', ['accounts' => $q, 'programs' => DB::table('wallet_programs')->orderBy('name')->get(), 'can' => $r->user()->allows('loyalty.manage')]);
    }

    public function enroll(Request $r)
    {
        $in = $r->validate(['program' => ['required', 'string'], 'numbers' => ['required', 'string', 'max:5000']]);

        return $this->guard(function () use ($r, $in) {
            $r->user()->allows('loyalty.manage') || throw new ApiError('You may not open wallets.', 'FORBIDDEN', 403);
            $p = DB::table('wallet_programs')->where('code', $in['program'])->first() ?: throw new ApiError('Program not found.', 'NOT_FOUND', 404);
            $n = 0;
            $miss = [];
            foreach (array_filter(array_map('trim', preg_split('/[\s,;]+/', $in['numbers']) ?: [])) as $num) {
                $c = Customer::where('number', $num)->first();
                $c ? ($this->w->openAccount($p, $c) && $n++) : $miss[] = $num;
            }
            Audit::record('wallet.enroll', 'wallet_program', $p->id, null, ['opened' => $n, 'missing' => $miss], null, null, $r->user()->id);

            return back()->with('ok', "Opened or found $n wallet(s).".($miss ? ' Not found: '.implode(', ', array_slice($miss, 0, 10)).'.' : ''));
        });
    }

    public function account(int $id)
    {
        $a = DB::table('wallet_accounts')->find($id) ?: abort(404);

        return view('loyalty.wallet_account', ['a' => $a, 'p' => DB::table('wallet_programs')->find($a->program_id), 'c' => Customer::find($a->customer_id), 'balance' => $this->w->balance($id), 'held' => $this->w->held($id),
            'ledger' => DB::table('wallet_ledger')->where('account_id', $id)->orderByDesc('id')->limit(100)->get(), 'holds' => DB::table('wallet_holds')->where('account_id', $id)->orderByDesc('id')->limit(20)->get(),
            'sites' => \App\Models\Site::pluck('name', 'id'), 'can' => request()->user()->allows('loyalty.manage')]);
    }

    public function topup(Request $r, int $id)
    {
        $in = $r->validate(['amount' => ['required', 'numeric', 'min:0.01'], 'token' => ['required', 'string', 'max:60'], 'reason' => ['nullable', 'string', 'max:200']]);

        return $this->guard(function () use ($r, $id, $in) {
            $r->user()->allows('loyalty.manage') || throw new ApiError('You may not top up wallets.', 'FORBIDDEN', 403);
            $rows = $this->w->topUp($id, (int) round($in['amount'] * 100), 'bo-topup:'.$in['token'], null, $r->user()->id, $in['reason'] ?? 'Top-up in the Back Office');
            Audit::record('wallet.topup', 'wallet_account', $id, null, ['cents' => $rows[0]->amount_cents], $in['reason'] ?? null, null, $r->user()->id);

            return back()->with('ok', 'Topped up.');
        });
    }

    public function adjust(Request $r, int $id)
    {
        $in = $r->validate(['amount' => ['required', 'numeric'], 'reason' => ['required', 'string', 'max:200'], 'token' => ['required', 'string', 'max:60']]);

        return $this->guard(function () use ($r, $id, $in) {
            $this->w->adjust($r->user(), $id, (int) round($in['amount'] * 100), $in['reason'], 'bo-adjust:'.$in['token']);

            return back()->with('ok', 'Adjusted.');
        });
    }

    public function accountState(Request $r, int $id)
    {
        return $this->guard(function () use ($r, $id) {
            $r->user()->allows('loyalty.manage') || throw new ApiError('You may not change wallets.', 'FORBIDDEN', 403);
            if ($r->input('do') === 'rotate') {
                $this->w->rotateSecret($id);
                Audit::record('wallet.rotate', 'wallet_account', $id, null, null, 'Offline code replaced', null, $r->user()->id);

                return back()->with('ok', 'The guest\'s offline code was replaced. Their app picks it up next time it is online.');
            }
            $to = (string) $r->input('status');
            in_array($to, ['active', 'frozen', 'closed'], true) || throw new ApiError('Unknown status.', 'VALIDATION_FAILED', 422);
            DB::table('wallet_accounts')->where('id', $id)->update(['status' => $to, 'updated_at' => now()]);
            Audit::record('wallet.account.status', 'wallet_account', $id, null, ['status' => $to], null, null, $r->user()->id);

            return back()->with('ok', 'Wallet is now '.$to.'.');
        });
    }

    public function holds(Request $r)
    {
        $holds = DB::table('wallet_holds as h')->join('wallet_accounts as a', 'a.id', '=', 'h.account_id')->join('customers as c', 'c.id', '=', 'a.customer_id')->join('wallet_programs as p', 'p.id', '=', 'a.program_id')
            ->orderByRaw("h.state = 'held' desc")->orderByDesc('h.id')->limit(200)->get(['h.*', 'c.display_name', 'p.code as program', 'p.currency']);
        $ex = DB::table('wallet_exceptions as e')->join('wallet_accounts as a', 'a.id', '=', 'e.account_id')->join('customers as c', 'c.id', '=', 'a.customer_id')->orderByRaw("e.status = 'open' desc")->orderByDesc('e.id')->limit(100)->get(['e.*', 'c.display_name', 'a.id as account']);

        return view('loyalty.wallet_holds', ['holds' => $holds, 'exceptions' => $ex, 'can' => $r->user()->allows('loyalty.manage')]);
    }

    public function holdRelease(Request $r, string $ref)
    {
        return $this->guard(function () use ($r, $ref) {
            $r->user()->allows('loyalty.manage') || throw new ApiError('You may not release holds.', 'FORBIDDEN', 403);
            $this->w->release($ref);
            Audit::record('wallet.hold.release', 'wallet_hold', $ref, null, null, null, null, $r->user()->id);

            return back()->with('ok', 'Hold released.');
        });
    }

    public function exceptionResolve(Request $r, int $id)
    {
        return $this->guard(function () use ($r, $id) {
            $this->w->resolveException($r->user(), $id);

            return back()->with('ok', 'Marked resolved.');
        });
    }
}
