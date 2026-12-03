<?php

namespace App\Services;

use App\Models\CloseItem;
use App\Models\Deferral;
use App\Models\FixedAsset;
use App\Models\GlAccount;
use App\Models\Setting;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The month-end close: a checklist (things the system can check itself, and things a person signs for), depreciation runs on the fixed asset register,
 * accrual and prepayment runs, and the rule that a month with an open checklist cannot be closed when Setting `close_requires_checklist` is on.
 */
class CloseService
{
    public const MANUAL = [
        'accruals_review' => 'Accruals and prepayments reviewed',
        'tax_reconciliation' => 'Tax reconciled (VAT return against the ledger)',
        'intercompany' => 'Intercompany balances agreed (or not applicable)',
        'statements_approved' => 'Financial statements approved',
    ];

    public function __construct(private readonly AccountingService $gl) {}

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function period(string $p): string
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p)) {
            throw ValidationException::withMessages(['period' => 'Choose a month.']);
        }

        return $p;
    }

    private function lastDay(string $period): string
    {
        return Carbon::createFromFormat('Y-m-d', $period.'-01')->endOfMonth()->toDateString();
    }

    private function next(string $period, int $n = 1): string
    {
        return Carbon::createFromFormat('Y-m-d', $period.'-01')->addMonthsNoOverflow($n)->format('Y-m');
    }

    // ------------------------------------------------------------ fixed assets

    private function account(mixed $id, string $field, array $types): int
    {
        $a = GlAccount::find((int) $id);
        if (! $a || ! in_array($a->type, $types, true)) {
            throw ValidationException::withMessages([$field => 'Choose an account of the right kind.']);
        }

        return $a->id;
    }

    public function saveAsset(User $by, array $in): FixedAsset
    {
        $this->need($by, 'accounting.manage');
        $tag = strtoupper(trim((string) ($in['tag'] ?? '')));
        $name = trim((string) ($in['name'] ?? ''));
        $cost = $this->cents($in['cost'] ?? '', 'cost');
        $res = $this->cents($in['residual'] ?? '0', 'residual');
        $life = (int) ($in['life_months'] ?? 0);
        if ($tag === '' || mb_strlen($tag) > 30 || FixedAsset::where('tag', $tag)->exists()) {
            throw ValidationException::withMessages(['tag' => 'Give the asset a unique tag.']);
        }
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Name the asset.']);
        }
        if ($cost <= 0 || $res >= $cost) {
            throw ValidationException::withMessages(['cost' => 'The cost must be above zero and above the residual value.']);
        }
        if ($life < 1 || $life > 600) {
            throw ValidationException::withMessages(['life_months' => 'Enter the useful life in months (1 to 600).']);
        }
        $date = AccountingService::parseDate($in['acquired_on'] ?? null, 'acquired_on');
        $site = ($in['site_id'] ?? '') === '' ? null : (int) $in['site_id'];
        if ($site && ! $by->canSeeSite($site)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        $a = FixedAsset::create(['tag' => $tag, 'name' => $name, 'site_id' => $site, 'acquired_on' => $date, 'cost_cents' => $cost, 'residual_cents' => $res, 'life_months' => $life,
            'asset_account_id' => $this->account($in['asset_account_id'] ?? 0, 'asset_account_id', ['asset']), 'accum_account_id' => $this->account($in['accum_account_id'] ?? 0, 'accum_account_id', ['asset', 'liability']),
            'expense_account_id' => $this->account($in['expense_account_id'] ?? 0, 'expense_account_id', ['expense']), 'created_by' => $by->id]);
        Audit::record('asset.create', 'fixed_asset', $a->id, null, ['tag' => $tag, 'cost_cents' => $cost]);

        return $a;
    }

    public function dispose(User $by, FixedAsset $a, mixed $date): FixedAsset
    {
        $this->need($by, 'accounting.manage');
        if ($a->status !== 'active') {
            throw new ApiError('That asset is already disposed.', 'BAD_STATE', 409);
        }
        $a->update(['status' => 'disposed', 'disposed_on' => AccountingService::parseDate($date, 'date')]);
        Audit::record('asset.dispose', 'fixed_asset', $a->id, ['status' => 'active'], ['status' => 'disposed']);

        return $a;
    }

    private function cents(mixed $v, string $field): int
    {
        $v = trim((string) $v);
        if (! preg_match('/^\d{1,12}(\.\d{1,2})?$/', $v)) {
            throw ValidationException::withMessages([$field => 'Enter an amount like 1200.50.']);
        }

        return (int) round((float) $v * 100);
    }

    /** What depreciation an asset takes in a month (straight line from the month of acquisition, never below its residual value). */
    public function depreciationFor(FixedAsset $a, string $period): int
    {
        $start = substr((string) $a->acquired_on, 0, 7);
        if ($period < $start || ($a->disposed_on && $period > substr((string) $a->disposed_on, 0, 7))) {
            return 0;
        }
        $base = (int) $a->cost_cents - (int) $a->residual_cents;
        $done = (int) DB::table('depreciation_runs')->where('fixed_asset_id', $a->id)->where('period', '<', $period)->sum('amount_cents');
        $month = (int) round($base / $a->life_months);

        return max(0, min($month, $base - $done));
    }

    /** Book the month's depreciation for every asset not yet depreciated for it. @return array{posted: int, amount: int} */
    public function runDepreciation(User $by, string $period): array
    {
        $this->need($by, 'accounting.post');
        $period = $this->period($period);
        $n = 0;
        $sum = 0;
        DB::transaction(function () use ($by, $period, &$n, &$sum) {
            foreach (FixedAsset::where('status', 'active')->orWhere(fn ($q) => $q->where('status', 'disposed')->where('disposed_on', '>=', $period.'-01'))->orderBy('id')->get() as $a) {
                if (DB::table('depreciation_runs')->where('fixed_asset_id', $a->id)->where('period', $period)->exists()) {
                    continue;
                }
                $amt = $this->depreciationFor($a, $period);
                if ($amt <= 0) {
                    continue;
                }
                $e = $this->gl->post($this->lastDay($period), 'Depreciation '.$period.': '.$a->name.' ('.$a->tag.')', [
                    ['account' => $a->expense_account_id, 'debit' => $amt, 'credit' => 0, 'site' => $a->site_id], ['account' => $a->accum_account_id, 'debit' => 0, 'credit' => $amt, 'site' => $a->site_id]],
                    ['site_id' => $a->site_id, 'source_type' => 'depreciation', 'source_id' => $a->id, 'source_event' => $period, 'prepared_by' => $by->id]);
                DB::table('depreciation_runs')->insert(['fixed_asset_id' => $a->id, 'period' => $period, 'amount_cents' => $amt, 'journal_entry_id' => $e?->id, 'created_at' => now(), 'updated_at' => now()]);
                $n++;
                $sum += $amt;
            }
            Audit::record('close.depreciation', 'gl_period', $period, null, ['assets' => $n, 'amount_cents' => $sum]);
        });

        return ['posted' => $n, 'amount' => $sum];
    }

    // ------------------------------------------------------------ accruals and prepayments

    public function saveDeferral(User $by, array $in): Deferral
    {
        $this->need($by, 'accounting.post');
        $kind = (string) ($in['kind'] ?? '');
        if (! in_array($kind, ['prepayment', 'accrual'], true)) {
            throw ValidationException::withMessages(['kind' => 'Choose prepayment or accrual.']);
        }
        $desc = trim((string) ($in['description'] ?? ''));
        if ($desc === '' || mb_strlen($desc) > 160) {
            throw ValidationException::withMessages(['description' => 'Describe it.']);
        }
        $months = $kind === 'accrual' ? 1 : (int) ($in['months'] ?? 0);
        if ($months < 1 || $months > 120) {
            throw ValidationException::withMessages(['months' => 'Spread it over 1 to 120 months.']);
        }
        $site = ($in['site_id'] ?? '') === '' ? null : (int) $in['site_id'];
        if ($site && ! $by->canSeeSite($site)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        $d = Deferral::create(['kind' => $kind, 'description' => $desc, 'total_cents' => $this->cents($in['total'] ?? '', 'total'), 'start_period' => $this->period((string) ($in['start_period'] ?? '')), 'months' => $months,
            'expense_account_id' => $this->account($in['expense_account_id'] ?? 0, 'expense_account_id', ['expense']), 'balance_account_id' => $this->account($in['balance_account_id'] ?? 0, 'balance_account_id', $kind === 'prepayment' ? ['asset'] : ['liability']),
            'site_id' => $site, 'created_by' => $by->id]);
        Audit::record('deferral.create', 'deferral', $d->id, null, ['kind' => $kind, 'total_cents' => $d->total_cents]);

        return $d;
    }

    public function cancelDeferral(User $by, Deferral $d): void
    {
        $this->need($by, 'accounting.post');
        $d->update(['status' => 'cancelled']);
        Audit::record('deferral.cancel', 'deferral', $d->id, null, null);
    }

    /** What a deferral books in a month: positive = charge to expense, negative = the reversal of an accrual; 0 when nothing is due. */
    public function deferralFor(Deferral $d, string $period): int
    {
        if ($d->status !== 'active') {
            return 0;
        }
        if ($d->kind === 'accrual') {
            return $period === $d->start_period ? (int) $d->total_cents : ($period === $this->next($d->start_period) ? -(int) $d->total_cents : 0);
        }
        $i = (int) Carbon::createFromFormat('Y-m-d', $d->start_period.'-01')->diffInMonths(Carbon::createFromFormat('Y-m-d', $period.'-01'), false);
        if ($i < 0 || $i >= $d->months) {
            return 0;
        }
        $each = intdiv((int) $d->total_cents, $d->months);

        return $i === $d->months - 1 ? (int) $d->total_cents - $each * ($d->months - 1) : $each;
    }

    /** @return array{posted: int, amount: int} */
    public function runDeferrals(User $by, string $period): array
    {
        $this->need($by, 'accounting.post');
        $period = $this->period($period);
        $n = 0;
        $sum = 0;
        DB::transaction(function () use ($by, $period, &$n, &$sum) {
            foreach (Deferral::where('status', 'active')->orderBy('id')->get() as $d) {
                $amt = $this->deferralFor($d, $period);
                if ($amt === 0 || DB::table('deferral_runs')->where('deferral_id', $d->id)->where('period', $period)->exists()) {
                    continue;
                }
                $a = abs($amt);
                $debitExpense = $amt > 0;
                $e = $this->gl->post($this->lastDay($period), ($debitExpense ? ucfirst($d->kind).' ' : 'Reversal of accrual ').$period.': '.$d->description, [
                    ['account' => $d->expense_account_id, 'debit' => $debitExpense ? $a : 0, 'credit' => $debitExpense ? 0 : $a, 'site' => $d->site_id], ['account' => $d->balance_account_id, 'debit' => $debitExpense ? 0 : $a, 'credit' => $debitExpense ? $a : 0, 'site' => $d->site_id]],
                    ['site_id' => $d->site_id, 'source_type' => 'deferral', 'source_id' => $d->id, 'source_event' => $period, 'prepared_by' => $by->id]);
                DB::table('deferral_runs')->insert(['deferral_id' => $d->id, 'period' => $period, 'amount_cents' => $amt, 'journal_entry_id' => $e?->id, 'created_at' => now(), 'updated_at' => now()]);
                $n++;
                $sum += $a;
                $last = $d->kind === 'accrual' ? $this->next($d->start_period) : $this->next($d->start_period, $d->months - 1);
                if ($period >= $last) {
                    $d->update(['status' => 'done']);
                }
            }
            Audit::record('close.deferrals', 'gl_period', $period, null, ['entries' => $n, 'amount_cents' => $sum]);
        });

        return ['posted' => $n, 'amount' => $sum];
    }

    // ------------------------------------------------------------ the checklist

    /** @return list<array{key: string, label: string, kind: string, ok: bool, detail: string, item: ?CloseItem, done: bool}> */
    public function checklist(User $u, string $period): array
    {
        $this->need($u, 'accounting.view');
        $period = $this->period($period);
        $end = $this->lastDay($period);
        $rows = [];
        $add = function (string $key, string $label, bool $ok, string $detail) use (&$rows) {
            $rows[] = ['key' => $key, 'label' => $label, 'kind' => 'auto', 'ok' => $ok, 'detail' => $detail];
        };
        if (\App\Models\Setting::get('stock_recon_required') === '1') {
            $add('stock_recon', 'Stock records reconciled to the inventory accounts (signed)', app(StockReconService::class)->signedFor($end), app(StockReconService::class)->signedFor($end) ? 'Signed' : 'No signed reconciliation as at '.$end);
        }
        $open = DB::table('journal_entries')->whereIn('status', ['draft', 'pending', 'approved'])->where('entry_date', 'like', $period.'-%')->count();
        $add('journals', 'No journals waiting (draft, submitted, approved)', $open === 0, $open ? "$open journal(s) not yet posted" : 'None waiting');
        $backlog = array_sum(app(PostingService::class)->backlog());
        $add('sales_posted', 'Everything posted to the ledger (sales, stock, bank, invoices)', $backlog === 0, $backlog ? "$backlog item(s) not yet posted: run Post to ledger" : 'Nothing waiting');
        $susp = (int) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')->where('journal_entries.status', 'posted')
            ->where(fn ($w) => $w->where('gl_accounts.system_key', 'suspense')->orWhere('gl_accounts.class', 'suspense'))->whereDate('journal_entries.entry_date', '<=', $end)->sum(DB::raw('journal_lines.debit_cents - journal_lines.credit_cents'));
        $add('suspense', 'Suspense accounts are clear', $susp === 0, $susp === 0 ? 'Zero' : 'Balance '.number_format($susp / 100, 2));
        try {
            $checks = collect(app(LedgerReportService::class)->checks($u)['checks']);
            $inv = $checks->firstWhere('label', 'Inventory against stock valuation');
            $add('inventory_recon', 'Inventory ledger agrees with the stock valuation', ($inv['diff'] ?? 1) === 0, 'Difference '.number_format(($inv['diff'] ?? 0) / 100, 2));
            $bad = $checks->filter(fn ($c) => str_starts_with($c['label'], 'Account: ') && $c['diff'] !== 0);
            $add('bank_recon', 'Bank and cash accounts agree with the ledger', $bad->isEmpty(), $bad->isEmpty() ? 'All agree' : $bad->count().' account(s) differ: '.$bad->pluck('label')->map(fn ($l) => substr($l, 9))->implode(', '));
        } catch (ApiError) {
            $add('inventory_recon', 'Inventory ledger agrees with the stock valuation', false, 'Needs a user who sees every site');
            $add('bank_recon', 'Bank and cash accounts agree with the ledger', false, 'Needs a user who sees every site');
        }
        $needDep = FixedAsset::where('status', 'active')->get()->filter(fn ($a) => $this->depreciationFor($a, $period) > 0 && ! DB::table('depreciation_runs')->where('fixed_asset_id', $a->id)->where('period', $period)->exists())->count();
        $add('depreciation', 'Depreciation run for the month', $needDep === 0, $needDep ? "$needDep asset(s) not yet depreciated" : 'Done or nothing due');
        $needDef = Deferral::where('status', 'active')->get()->filter(fn ($d) => $this->deferralFor($d, $period) !== 0 && ! DB::table('deferral_runs')->where('deferral_id', $d->id)->where('period', $period)->exists())->count();
        $add('deferrals', 'Accruals and prepayments run for the month', $needDef === 0, $needDef ? "$needDef schedule(s) not yet run" : 'Done or nothing due');
        $unapproved = DB::table('supplier_invoices')->where('status', 'entered')->whereDate('invoice_date', '<=', $end)->whereDate('invoice_date', '>=', $period.'-01')->count();
        $add('ap_invoices', 'Supplier invoices of the month approved or disputed', $unapproved === 0, $unapproved ? "$unapproved invoice(s) still waiting for approval" : 'None waiting');

        $signed = CloseItem::where('period', $period)->get()->keyBy('item_key');
        foreach (self::MANUAL as $key => $label) {
            $s = $signed[$key] ?? null;
            $rows[] = ['key' => $key, 'label' => $label, 'kind' => 'manual', 'ok' => (bool) $s, 'detail' => $s ? ($s->status === 'na' ? 'Not applicable' : 'Signed').($s->note ? ': '.$s->note : '') : 'Not signed off'];
        }
        foreach ($rows as &$r) {
            $s = $signed[$r['key']] ?? null;
            $r['item'] = $s;
            $r['done'] = $r['ok'] || (bool) $s;
        }
        unset($r);

        return $rows;
    }

    /** Sign for an item (done), or mark it not applicable. A failing automatic item can be signed over with a note. */
    public function signOff(User $by, string $period, string $key, string $status, ?string $note, ?string $evidence = null): CloseItem
    {
        $this->need($by, 'accounting.close');
        $period = $this->period($period);
        if (! in_array($status, ['done', 'na'], true)) {
            throw ValidationException::withMessages(['status' => 'Choose done or not applicable.']);
        }
        $known = collect($this->checklist($by, $period))->firstWhere('key', $key);
        if (! $known) {
            throw new ApiError('That checklist item does not exist.', 'NOT_FOUND', 404);
        }
        if ($known['kind'] === 'auto' && ! $known['ok'] && trim((string) $note) === '') {
            throw ValidationException::withMessages(['note' => 'This check is failing. Say why it can be signed over.']);
        }
        $i = CloseItem::updateOrCreate(['period' => $period, 'item_key' => $key], ['status' => $status, 'note' => $note ? mb_substr(trim($note), 0, 255) : null, 'evidence' => $evidence ? mb_substr(trim($evidence), 0, 255) : null, 'done_by' => $by->id, 'done_at' => now()]);
        Audit::record('close.signoff', 'gl_period', $period, null, ['item' => $key, 'status' => $status], $note);

        return $i;
    }

    public function unsign(User $by, string $period, string $key): void
    {
        $this->need($by, 'accounting.close');
        CloseItem::where('period', $this->period($period))->where('item_key', $key)->delete();
        Audit::record('close.unsign', 'gl_period', $period, ['item' => $key], null);
    }

    /** Called by the ledger's close when the checklist is required. */
    public function assertReady(User $by, string $period): void
    {
        $open = collect($this->checklist($by, $period))->reject(fn ($r) => $r['done'])->pluck('label');
        if ($open->isNotEmpty()) {
            throw new ApiError('The close checklist for '.$period.' is not complete: '.$open->implode('; ').'.', 'BAD_STATE', 409);
        }
        $stm = CloseItem::where('period', $period)->where('item_key', 'statements_approved')->first();
        if ($stm && (int) $stm->done_by === $by->id && Setting::get('close_segregation')) {
            throw new ApiError('The financial statements must be approved by someone other than the person closing the month.', 'BAD_STATE', 409);
        }
    }
}
