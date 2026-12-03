<?php

namespace App\Services;

use App\Models\FinancialAccount;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\StockBalance;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The books as statements: trial balance, general ledger, profit and loss, balance sheet, cash flow, and checks of the ledger against the stock and cash
 * sub-ledgers. Only posted entries count. A user limited to some sites sees only the lines booked to those sites. Amounts are cents.
 */
class LedgerReportService
{
    public const TYPES = [
        'trial_balance' => ['Trial balance', 'Every account with its balance on the debit or credit side, as at a date.'],
        'ledger' => ['General ledger', 'The postings on one account with a running balance.'],
        'profit_loss' => ['Profit & Loss', 'Revenue, cost of sales and expenses for a period.'],
        'balance_sheet' => ['Balance sheet', 'What the business owns and owes, as at a date.'],
        'cash_flow' => ['Cash flow statement', 'Cash in and out of bank and cash accounts, by cash-flow item.'],
        'checks' => ['Ledger checks', 'The ledger compared with stock valuation and account balances, and what is not posted yet.'],
    ];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u): void
    {
        if (! $u->allows('accounting.view')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    /** @return list<int>|null null = every site */
    private function sites(User $u, ?int $site): ?array
    {
        $mine = $u->siteIds();
        if ($site) {
            if ($mine !== null && ! in_array($site, $mine, true)) {
                throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            }

            return [$site];
        }

        return $mine;
    }

    private function base(?array $sites): Builder
    {
        return DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')
            ->where('journal_entries.status', 'posted')->when($sites !== null, fn ($q) => $q->whereIn('journal_lines.site_id', $sites));
    }

    private function range(mixed $from, mixed $to): array
    {
        $f = AccountingService::parseDate($from, 'from');
        $t = AccountingService::parseDate($to, 'to');
        if ($f > $t) {
            $this->fail('from', 'The start date is after the end date.');
        }

        return [$f, $t];
    }

    /** Net per account (debit minus credit) for entries in a date window. @return array<int, array{d: int, c: int}> */
    private function totals(?array $sites, ?string $from, string $to): array
    {
        $q = $this->base($sites)->where('journal_entries.entry_date', '<=', $to)->when($from, fn ($q) => $q->where('journal_entries.entry_date', '>=', $from))
            ->groupBy('journal_lines.gl_account_id')->selectRaw('journal_lines.gl_account_id as id, sum(journal_lines.debit_cents) as d, sum(journal_lines.credit_cents) as c')->get();
        $out = [];
        foreach ($q as $r) {
            $out[(int) $r->id] = ['d' => (int) $r->d, 'c' => (int) $r->c];
        }

        return $out;
    }

    private function natural(GlAccount $a, array $t): int
    {
        $d = $t['d'] ?? 0;
        $c = $t['c'] ?? 0;

        return $a->isDebitNormal() ? $d - $c : $c - $d;
    }

    public function trialBalance(User $u, mixed $asOf, ?int $site = null): array
    {
        $this->need($u);
        $asOf = AccountingService::parseDate($asOf, 'to');
        $tot = $this->totals($this->sites($u, $site), null, $asOf);
        $rows = [];
        $dr = $cr = 0;
        foreach (GlAccount::orderBy('code')->get() as $a) {
            $t = $tot[$a->id] ?? null;
            if (! $t && ! $a->is_active) {
                continue;
            }
            $net = ($t['d'] ?? 0) - ($t['c'] ?? 0);
            if (! $t && ! $a->system_key) {
                continue;
            }
            $rows[] = ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'type' => $a->type, 'debit' => max(0, $net), 'credit' => max(0, -$net)];
            $dr += max(0, $net);
            $cr += max(0, -$net);
        }
        $table = [['Code', 'Account', 'Debit', 'Credit']];
        foreach ($rows as $r) {
            $table[] = [$r['code'], $r['name'], $this->m($r['debit']), $this->m($r['credit'])];
        }
        $table[] = ['', 'Total', $this->m($dr), $this->m($cr)];

        return ['as_of' => $asOf, 'rows' => $rows, 'debit' => $dr, 'credit' => $cr, 'balanced' => $dr === $cr, 'filtered' => $this->sites($u, $site) !== null, 'table' => $table];
    }

    public function ledger(User $u, int $accountId, mixed $from, mixed $to, ?int $site = null): array
    {
        $this->need($u);
        [$from, $to] = $this->range($from, $to);
        $a = GlAccount::find($accountId) ?? $this->fail('account', 'Choose an account.');
        $sites = $this->sites($u, $site);
        $open = $this->base($sites)->where('gl_accounts.id', $a->id)->where('journal_entries.entry_date', '<', $from)->selectRaw('coalesce(sum(debit_cents),0) d, coalesce(sum(credit_cents),0) c')->first();
        $bal = $this->natural($a, ['d' => (int) $open->d, 'c' => (int) $open->c]);
        $opening = $bal;
        $rows = [];
        $lines = $this->base($sites)->where('gl_accounts.id', $a->id)->whereBetween('journal_entries.entry_date', [$from, $to])->orderBy('journal_entries.entry_date')->orderBy('journal_lines.id')
            ->get(['journal_entries.id as eid', 'journal_entries.number', 'journal_entries.entry_date as date', 'journal_entries.description', 'journal_lines.debit_cents as d', 'journal_lines.credit_cents as c', 'journal_lines.site_id as site', 'journal_lines.memo']);
        foreach ($lines as $l) {
            $bal += $a->isDebitNormal() ? $l->d - $l->c : $l->c - $l->d;
            $rows[] = ['entry' => (int) $l->eid, 'number' => $l->number, 'date' => substr((string) $l->date, 0, 10), 'description' => $l->description, 'debit' => (int) $l->d, 'credit' => (int) $l->c, 'balance' => $bal];
        }
        $table = [['Date', 'Entry', 'Description', 'Debit', 'Credit', 'Balance'], [$from, '', 'Opening balance', '', '', $this->m($opening)]];
        foreach ($rows as $r) {
            $table[] = [$r['date'], $r['number'], $r['description'], $this->m($r['debit']), $this->m($r['credit']), $this->m($r['balance'])];
        }

        return ['account' => $a, 'from' => $from, 'to' => $to, 'opening' => $opening, 'closing' => $bal, 'rows' => $rows, 'table' => $table];
    }

    public function profitLoss(User $u, mixed $from, mixed $to, ?int $site = null): array
    {
        $this->need($u);
        [$from, $to] = $this->range($from, $to);
        $tot = $this->totals($this->sites($u, $site), $from, $to);
        $sec = ['revenue' => ['Revenue', []], 'cogs' => ['Cost of sales', []], 'staff' => ['Staff costs', []], 'opex' => ['Operating expenses', []], 'other' => ['Other income', []], 'depr' => ['Depreciation', []], 'finance' => ['Finance costs', []], 'tax' => ['Income tax', []]];
        foreach (GlAccount::whereIn('type', ['revenue', 'expense'])->orderBy('code')->get() as $a) {
            $amt = $this->natural($a, $tot[$a->id] ?? []);
            if ($amt === 0 && ! isset($tot[$a->id])) {
                continue;
            }
            $key = $a->type === 'revenue' ? ($a->class === 'other' ? 'other' : 'revenue') : (in_array($a->class, ['cogs', 'staff', 'depr', 'finance', 'tax'], true) ? $a->class : 'opex');
            $sec[$key][1][] = ['code' => $a->code, 'name' => $a->name, 'amount' => $a->type === 'revenue' ? $amt : $amt];
        }
        $sum = fn ($k) => array_sum(array_column($sec[$k][1], 'amount'));
        $revenue = $sum('revenue');
        $cogs = $sum('cogs');
        $gross = $revenue - $cogs;
        $operating = $gross - $sum('staff') - $sum('opex');
        $net = $operating + $sum('other') - $sum('depr') - $sum('finance');
        $beforeTax = $net;
        $net -= $sum('tax');
        $table = [['Section', 'Account', 'Amount']];
        foreach ($sec as $k => [$label, $rows]) {
            if (! $rows && in_array($k, ['other', 'depr', 'finance', 'tax'], true)) {
                continue;
            }
            foreach ($rows as $r) {
                $table[] = [$label, $r['code'].' '.$r['name'], $this->m($r['amount'])];
            }
            $table[] = [$label, 'Total '.strtolower($label), $this->m($sum($k))];
            if ($k === 'cogs') {
                $table[] = ['', 'Gross profit', $this->m($gross)];
            }
        }
        $table[] = ['', 'Net profit', $this->m($net)];

        return ['from' => $from, 'to' => $to, 'sections' => $sec, 'totals' => ['revenue' => $revenue, 'cogs' => $cogs, 'gross' => $gross, 'staff' => $sum('staff'), 'opex' => $sum('opex'), 'other' => $sum('other'), 'depr' => $sum('depr'), 'finance' => $sum('finance'), 'tax' => $sum('tax'), 'before_tax' => $beforeTax, 'net' => $net], 'table' => $table];
    }

    public function balanceSheet(User $u, mixed $asOf, ?int $site = null): array
    {
        $this->need($u);
        $asOf = AccountingService::parseDate($asOf, 'to');
        $tot = $this->totals($this->sites($u, $site), null, $asOf);
        $sec = ['asset' => ['Assets', []], 'liability' => ['Liabilities', []], 'equity' => ['Equity', []]];
        $profit = 0;
        foreach (GlAccount::orderBy('code')->get() as $a) {
            $amt = $this->natural($a, $tot[$a->id] ?? []);
            if ($a->type === 'revenue') {
                $profit += $amt;
            } elseif ($a->type === 'expense') {
                $profit -= $amt;
            } elseif ($amt !== 0 || isset($tot[$a->id])) {
                $sec[$a->type][1][] = ['code' => $a->code, 'name' => $a->name, 'amount' => $amt];
            }
        }
        $sec['equity'][1][] = ['code' => '', 'name' => 'Profit kept in the business (all periods to date)', 'amount' => $profit];
        $sum = fn ($k) => array_sum(array_column($sec[$k][1], 'amount'));
        $assets = $sum('asset');
        $le = $sum('liability') + $sum('equity');
        $table = [['Section', 'Account', 'Amount']];
        foreach ($sec as $k => [$label, $rows]) {
            foreach ($rows as $r) {
                $table[] = [$label, trim($r['code'].' '.$r['name']), $this->m($r['amount'])];
            }
            $table[] = [$label, 'Total '.strtolower($label), $this->m($sum($k))];
        }

        return ['as_of' => $asOf, 'sections' => $sec, 'assets' => $assets, 'liabilities' => $sum('liability'), 'equity' => $sum('equity'), 'balanced' => $assets === $le, 'table' => $table];
    }

    /**
     * Direct method. For every entry that touches a cash or bank account, the cash it moved is explained line by line by the other side of the entry:
     * each other line's credit minus debit is cash that came from (or went to) that account's cash-flow item. Moves between two cash accounts cancel.
     */
    public function cashFlow(User $u, mixed $from, mixed $to, ?int $site = null): array
    {
        $this->need($u);
        [$from, $to] = $this->range($from, $to);
        $sites = $this->sites($u, $site);
        $cashIds = GlAccount::where('class', 'cash')->pluck('id')->all();
        $cashAt = function (string $date, bool $inclusive) use ($sites, $cashIds) {
            $r = $this->base($sites)->whereIn('gl_accounts.id', $cashIds)->where('journal_entries.entry_date', $inclusive ? '<=' : '<', $date)->selectRaw('coalesce(sum(debit_cents),0) d, coalesce(sum(credit_cents),0) c')->first();

            return (int) $r->d - (int) $r->c;
        };
        $opening = $cashAt($from, false);
        $closing = $cashAt($to, true);
        $entryIds = $this->base($sites)->whereIn('gl_accounts.id', $cashIds)->whereBetween('journal_entries.entry_date', [$from, $to])->distinct()->pluck('journal_entries.id')->all();
        $cf = DB::table('cf_items')->get()->keyBy('id');
        $by = [];
        foreach (array_chunk($entryIds, 400) as $chunk) {
            $lines = DB::table('journal_lines')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')->whereIn('journal_entry_id', $chunk)->where(fn ($q) => $q->whereNull('gl_accounts.class')->orWhere('gl_accounts.class', '!=', 'cash'))
                ->get(['gl_accounts.cf_item_id as cf', 'journal_lines.debit_cents as d', 'journal_lines.credit_cents as c']);
            foreach ($lines as $l) {
                $k = $l->cf ? (int) $l->cf : 0;
                $by[$k] = ($by[$k] ?? 0) + (int) $l->c - (int) $l->d;
            }
        }
        $sections = ['operating' => ['Operating activities', []], 'investing' => ['Investing activities', []], 'financing' => ['Financing activities', []]];
        foreach ($by as $k => $amt) {
            if ($amt === 0) {
                continue;
            }
            $item = $k ? $cf[$k] : null;
            $sections[$item->section ?? 'operating'][1][] = ['name' => $item->name ?? 'Not classified', 'amount' => $amt];
        }
        $net = array_sum($by);
        $table = [['Section', 'Item', 'Amount']];
        foreach ($sections as [$label, $rows]) {
            foreach ($rows as $r) {
                $table[] = [$label, $r['name'], $this->m($r['amount'])];
            }
            $table[] = [$label, 'Net cash', $this->m(array_sum(array_column($rows, 'amount')))];
        }
        $table[] = ['', 'Opening cash', $this->m($opening)];
        $table[] = ['', 'Closing cash', $this->m($closing)];

        return ['from' => $from, 'to' => $to, 'sections' => $sections, 'net' => $net, 'opening' => $opening, 'closing' => $closing, 'reconciles' => $opening + $net === $closing, 'table' => $table];
    }

    /** The ledger against its sub-ledgers. Only for users who see every site, since the sub-ledgers are not split by the user's sites here. */
    public function checks(User $u): array
    {
        $this->need($u);
        if ($u->siteIds() !== null) {
            throw new ApiError('The ledger checks cover every site.', 'FORBIDDEN', 403);
        }
        $tot = $this->totals(null, null, '9999-12-31');
        $gl = fn (string $key) => $this->natural(ChartService::byKey($key), $tot[ChartService::byKey($key)->id] ?? []);
        $stock = 0;
        foreach (StockBalance::where('qty', '!=', 0)->get(['qty', 'avg_cost']) as $b) {
            $stock += (int) round((float) $b->qty * (float) $b->avg_cost);
        }
        $rows = [['What', 'Ledger', 'Other books', 'Difference', 'Note'], ];
        $out = [['label' => 'Inventory against stock valuation', 'ledger' => $gl('inventory'), 'other' => $stock, 'note' => 'Differs while stock movements are unposted, or where movements had no cost.']];
        foreach (FinancialAccount::orderBy('name')->get() as $fa) {
            $glA = ChartService::forFinancial($fa);
            $out[] = ['label' => 'Account: '.$fa->name, 'ledger' => $this->natural($glA, $tot[$glA->id] ?? []), 'other' => $fa->balanceCents(), 'note' => 'Differs until account entries are posted.'];
        }
        $rec = ChartService::byKey('customer_receivable');
        $out[] = ['label' => 'Customer accounts against the account ledgers', 'ledger' => $this->natural($rec, $tot[$rec->id] ?? []), 'other' => (int) DB::table('customer_ledger')->sum('amount_cents'), 'note' => 'Differs until account charges and payments are posted.'];
        $gc = ChartService::byKey('gift_card_liability');
        $out[] = ['label' => 'Gift card liability against card balances', 'ledger' => $this->natural($gc, $tot[$gc->id] ?? []), 'other' => (int) DB::table('gift_card_ledger')->sum('amount_cents'), 'note' => 'Differs until gift card movements are posted.'];
        $ed = ChartService::byKey('event_deposits');
        $out[] = ['label' => 'Event deposits against event ledgers', 'ledger' => $this->natural($ed, $tot[$ed->id] ?? []), 'other' => (int) DB::table('event_ledger')->sum('amount_cents'), 'note' => 'Differs until event payments and invoices are posted.'];
        foreach ($out as &$o) {
            $o['diff'] = $o['ledger'] - $o['other'];
            $rows[] = [$o['label'], $this->m($o['ledger']), $this->m($o['other']), $this->m($o['diff']), $o['note']];
        }
        unset($o);
        $unvalued = DB::table('stock_ledger')->whereNull('unit_cost_cents')->where('qty', '!=', 0)->where('type', '!=', 'revaluation')->count();
        $suspense = $gl('suspense');
        $backlog = app(PostingService::class)->backlog();

        return ['checks' => $out, 'suspense' => $suspense, 'unvalued' => $unvalued, 'backlog' => $backlog, 'pending' => JournalEntry::where('status', 'pending')->count(), 'table' => $rows];
    }

    private function m(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /** CSV for any report's `table`; cells that start with = + - @ are prefixed so a spreadsheet cannot run them. */
    public function csv(array $table): string
    {
        $fh = fopen('php://temp', 'r+');
        foreach ($table as $row) {
            fputcsv($fh, array_map(fn ($c) => is_string($c) && $c !== '' && in_array($c[0], ['=', '+', '-', '@'], true) && ! is_numeric($c) ? "'".$c : $c, $row), ',', '"', '\\');
        }
        rewind($fh);

        return (string) stream_get_contents($fh);
    }
}
