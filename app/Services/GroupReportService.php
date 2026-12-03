<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Currency;
use App\Models\GlAccount;
use App\Models\IcTransaction;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Group accounts. Each company's books are translated into the group (reporting) currency with the approved exchange rates: the balance sheet at the
 * closing rate, income and expenses at the average of the rates on the first and last day. Intercompany balances and income/charges are then removed.
 * Whatever is left over from rate movements and one-sided intercompany postings is shown as the currency translation reserve, so the group accounts always balance.
 * Delegated to by FinanceReportService. Money is in cents of the group currency.
 */
class GroupReportService
{
    public const GROUP = ['group' => 'Group and consolidation'];

    public const TYPES = [
        'consolidated_trial_balance' => ['Consolidated trial balance', 'Every account of every company, translated to the group currency, with intercompany removed.', ['from', 'to'], 'accounting.view', 'group'],
        'consolidated_income_statement' => ['Consolidated income statement', 'Revenue and expenses for each company and the group, with intercompany income and charges removed.', ['from', 'to'], 'accounting.view', 'group'],
        'consolidated_balance_sheet' => ['Consolidated balance sheet', 'What the group owns and owes as at a date, with intercompany balances removed.', ['to'], 'accounting.view', 'group'],
        'intercompany_balances' => ['Intercompany balances', 'What each company is owed by each other company as at a date, in both currencies, and the difference.', ['to'], 'accounting.view', 'group'],
        'elimination_schedule' => ['Elimination schedule', 'The intercompany balances, income and charges taken out of the group accounts, company by company.', ['from', 'to'], 'accounting.view', 'group'],
        'company_comparison' => ['Company comparison', 'Revenue, expenses and profit of each company in the group currency, outside the group only.', ['from', 'to'], 'accounting.view', 'group'],
        'rates_used' => ['Exchange rates used', 'The closing and average rate applied to each company for the period.', ['from', 'to'], 'accounting.view', 'group'],
    ];

    private const IC = ['ic_receivable', 'ic_payable', 'ic_income', 'ic_expense'];

    public function run(User $u, string $type, array $p): array
    {
        if ($u->siteIds() !== null) {
            throw new ApiError('Group reports need access to every site.', 'FORBIDDEN', 403);
        }
        $out = $this->{lcfirst(str_replace('_', '', ucwords($type, '_')))}($p);
        $out['note'] = trim(($out['note'] ?? '').' Amounts are in '.$this->group().'.');

        return $out;
    }

    public function group(): string
    {
        return FxService::reporting() ?? CompanyService::home()?->currency ?? 'KES';
    }

    private function range(array $p, bool $needFrom = true): array
    {
        $d = fn (string $k, string $def) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p[$k] ?? '')) && checkdate((int) substr($p[$k], 5, 2), (int) substr($p[$k], 8, 2), (int) substr($p[$k], 0, 4)) ? $p[$k] : $def;
        $from = $d('from', now()->startOfMonth()->toDateString());
        $to = $d('to', now()->toDateString());
        if ($needFrom && $from > $to) {
            throw ValidationException::withMessages(['from' => 'The start date is after the end date.']);
        }

        return [$from, $to];
    }

    /** What 1 minor unit of $from becomes in minor units of $to on a date. */
    public function factor(string $from, string $to, string $date): float
    {
        if ($from === $to) {
            return 1.0;
        }
        $r = app(FxService::class)->rateAt($from, $to, Carbon::parse($date)->endOfDay());
        $mf = Currency::find($from)?->minor_units;
        $mt = Currency::find($to)?->minor_units;
        if (! $r || $mf === null || $mt === null) {
            throw new ApiError('There is no approved exchange rate between '.$from.' and '.$to.' for '.$date.'. Add one under Exchange Rates.', 'FX_MISSING', 422);
        }
        $e8 = (float) $r[0]->rate_e8;
        $f = $r[1] ? 1e8 / $e8 : $e8 / 1e8;

        return $f * (10 ** ((int) $mt - (int) $mf));
    }

    private function companies(): \Illuminate\Support\Collection
    {
        $c = Company::where('is_active', true)->orderBy('code')->get();
        if ($c->isEmpty()) {
            // A business with one legal entity has not set companies up: its books are the home company's, made here the first time they are asked for.
            Company::create(['code' => 'MAIN', 'name' => (string) (\App\Models\Setting::get('business_name') ?: 'Main company'), 'currency' => $this->group(), 'is_home' => true, 'is_active' => true]);
            $c = Company::where('is_active', true)->orderBy('code')->get();
        }

        return $c;
    }

    /**
     * One company's translated books: net (debit minus credit) per account, the profit before the period, and the translation difference.
     * mode 'period': balance sheet at closing, income at average. mode 'bs': everything at closing and all earlier profit carried as one line.
     *
     * @return array{rows: array<int, int>, bf: int, reserve: int, closing: float, average: float}
     */
    private function book(Company $c, string $from, string $to, string $mode): array
    {
        $group = $this->group();
        $closing = $this->factor($c->currency, $group, $to);
        $average = $mode === 'bs' ? $closing : ($this->factor($c->currency, $group, $from) + $closing) / 2;
        $base = fn () => CompanyService::scope(DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')->where('journal_entries.status', 'posted'), $c);
        $rows = [];
        $sum = 0;
        $bs = $base()->whereIn('gl_accounts.type', ['asset', 'liability', 'equity'])->whereDate('journal_entries.entry_date', '<=', $to)->groupBy('journal_lines.gl_account_id')->selectRaw('journal_lines.gl_account_id as id, sum(journal_lines.debit_cents) - sum(journal_lines.credit_cents) as n')->get();
        foreach ($bs as $r) {
            $rows[(int) $r->id] = (int) round((int) $r->n * $closing);
        }
        $plq = $base()->whereIn('gl_accounts.type', ['revenue', 'expense']);
        $bf = 0;
        if ($mode === 'bs') {
            $bf = (int) round((int) (clone $plq)->whereDate('journal_entries.entry_date', '<=', $to)->selectRaw('coalesce(sum(journal_lines.debit_cents) - sum(journal_lines.credit_cents), 0) as n')->first()->n * $closing);
        } else {
            foreach ((clone $plq)->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)->groupBy('journal_lines.gl_account_id')->selectRaw('journal_lines.gl_account_id as id, sum(journal_lines.debit_cents) - sum(journal_lines.credit_cents) as n')->get() as $r) {
                $rows[(int) $r->id] = (int) round((int) $r->n * $average);
            }
            $bf = (int) round((int) (clone $plq)->whereDate('journal_entries.entry_date', '<', $from)->selectRaw('coalesce(sum(journal_lines.debit_cents) - sum(journal_lines.credit_cents), 0) as n')->first()->n * $closing);
        }
        $reserve = -(array_sum($rows) + $bf);

        return ['rows' => $rows, 'bf' => $bf, 'reserve' => $reserve, 'closing' => $closing, 'average' => $average];
    }

    /** @return array{books: array<int, array>, accounts: \Illuminate\Support\Collection, ic: array<int, int>} */
    private function consolidate(string $from, string $to, string $mode): array
    {
        $books = [];
        foreach ($this->companies() as $c) {
            $books[$c->id] = ['company' => $c] + $this->book($c, $from, $to, $mode);
        }
        $ic = [];
        foreach (self::IC as $k) {
            $ic[ChartService::byKey($k)->id] = $k;
        }

        return ['books' => $books, 'accounts' => GlAccount::orderBy('code')->get(), 'ic' => $ic];
    }

    private function consolidatedTrialBalance(array $p): array
    {
        [$from, $to] = $this->range($p);
        $x = $this->consolidate($from, $to, 'period');
        $rows = [];
        $dr = $cr = 0;
        $elim = 0;
        $bf = 0;
        $res = 0;
        foreach ($x['books'] as $b) {
            $bf += $b['bf'];
            $res += $b['reserve'];
        }
        foreach ($x['accounts'] as $a) {
            $n = 0;
            foreach ($x['books'] as $b) {
                $n += $b['rows'][$a->id] ?? 0;
            }
            if (isset($x['ic'][$a->id])) {
                $elim += $n;

                continue;
            }
            if ($n === 0) {
                continue;
            }
            $rows[] = ['code' => $a->code, 'name' => $a->name, 'debit' => max($n, 0), 'credit' => max(-$n, 0)];
            $dr += max($n, 0);
            $cr += max(-$n, 0);
        }
        $extra = [['', 'Profit brought forward (before '.$from.')', $bf], ['', 'Currency translation reserve', $res + $elim]];
        foreach ($extra as [$c, $nm, $n]) {
            if ($n !== 0) {
                $rows[] = ['code' => $c, 'name' => $nm, 'debit' => max($n, 0), 'credit' => max(-$n, 0)];
                $dr += max($n, 0);
                $cr += max(-$n, 0);
            }
        }
        $rows[] = ['code' => '', 'name' => 'Total', 'debit' => $dr, 'credit' => $cr];

        return ['columns' => ['code' => ['Code', 'text'], 'name' => ['Account', 'text'], 'debit' => ['Debit', 'money'], 'credit' => ['Credit', 'money']], 'rows' => $rows, 'note' => 'Intercompany accounts are removed. The translation reserve holds rate differences and any intercompany difference.'];
    }

    private function consolidatedIncomeStatement(array $p): array
    {
        [$from, $to] = $this->range($p);
        $x = $this->consolidate($from, $to, 'period');
        $cols = ['name' => ['Account', 'text']];
        foreach ($x['books'] as $id => $b) {
            $cols['c'.$id] = [$b['company']->code, 'money'];
        }
        $cols['total'] = ['Group', 'money'];
        $rows = [];
        $tot = ['revenue' => [], 'expense' => []];
        foreach (['revenue' => 'Revenue', 'expense' => 'Expenses'] as $type => $label) {
            $rows[] = ['name' => $label] + array_fill_keys(array_diff(array_keys($cols), ['name']), null);
            $sums = array_fill_keys(array_keys($x['books']), 0);
            foreach ($x['accounts']->where('type', $type) as $a) {
                if (isset($x['ic'][$a->id])) {
                    continue;
                }
                $line = ['name' => $a->code.' '.$a->name];
                $t = 0;
                $any = false;
                foreach ($x['books'] as $id => $b) {
                    $n = $b['rows'][$a->id] ?? 0;
                    $v = $type === 'revenue' ? -$n : $n;
                    $line['c'.$id] = $v;
                    $sums[$id] += $v;
                    $t += $v;
                    $any = $any || $n !== 0;
                }
                if ($any) {
                    $rows[] = $line + ['total' => $t];
                }
            }
            $tr = ['name' => 'Total '.strtolower($label)];
            foreach ($sums as $id => $v) {
                $tr['c'.$id] = $v;
            }
            $tr['total'] = array_sum($sums);
            $rows[] = $tr;
            $tot[$type] = $sums;
        }
        $pr = ['name' => 'Profit'];
        foreach ($x['books'] as $id => $b) {
            $pr['c'.$id] = $tot['revenue'][$id] - $tot['expense'][$id];
        }
        $pr['total'] = array_sum($tot['revenue']) - array_sum($tot['expense']);
        $rows[] = $pr;

        return ['columns' => $cols, 'rows' => $rows, 'note' => 'Intercompany income and charges are removed. Each company is translated at the average rate for the period.'];
    }

    private function consolidatedBalanceSheet(array $p): array
    {
        [, $to] = $this->range($p, false);
        $x = $this->consolidate('1970-01-01', $to, 'bs');
        $rows = [];
        $sections = ['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Equity'];
        $totals = [];
        $bf = array_sum(array_column($x['books'], 'bf'));
        $res = array_sum(array_column($x['books'], 'reserve'));
        $elim = 0;
        foreach ($x['accounts'] as $a) {
            if (isset($x['ic'][$a->id])) {
                foreach ($x['books'] as $b) {
                    $elim += $b['rows'][$a->id] ?? 0;
                }
            }
        }
        foreach ($sections as $type => $label) {
            $rows[] = ['name' => $label, 'amount' => null];
            $t = 0;
            foreach ($x['accounts']->where('type', $type) as $a) {
                if (isset($x['ic'][$a->id])) {
                    continue;
                }
                $n = 0;
                foreach ($x['books'] as $b) {
                    $n += $b['rows'][$a->id] ?? 0;
                }
                if ($n === 0) {
                    continue;
                }
                $v = $type === 'asset' ? $n : -$n;
                $rows[] = ['name' => $a->code.' '.$a->name, 'amount' => $v];
                $t += $v;
            }
            if ($type === 'equity') {
                $rows[] = ['name' => 'Profit to date (all periods)', 'amount' => -$bf];
                $rows[] = ['name' => 'Currency translation reserve', 'amount' => -($res + $elim)];
                $t += -$bf - ($res + $elim);
            }
            $rows[] = ['name' => 'Total '.strtolower($label), 'amount' => $t];
            $totals[$type] = $t;
        }
        $rows[] = ['name' => 'Check: assets less liabilities and equity', 'amount' => $totals['asset'] - $totals['liability'] - $totals['equity']];

        return ['columns' => ['name' => ['Account', 'text'], 'amount' => ['Amount', 'money']], 'rows' => $rows, 'note' => 'Everything is translated at the closing rate on '.$to.'. Intercompany balances are removed.'];
    }

    private function intercompanyBalances(array $p): array
    {
        [, $to] = $this->range($p, false);
        $co = Company::pluck('code', 'id');
        $pairs = [];
        foreach (IcTransaction::whereDate('tx_date', '<=', $to)->where(fn ($q) => $q->where('status', 'open')->orWhereDate('settled_on', '>', $to))->get() as $t) {
            $k = $t->from_company_id.'-'.$t->to_company_id;
            $pairs[$k] ??= ['from' => $t->from_company_id, 'to' => $t->to_company_id, 'fc' => $t->from_currency, 'tc' => $t->to_currency, 'n' => 0, 'a' => 0, 'b' => 0];
            $pairs[$k]['n']++;
            $pairs[$k]['a'] += (int) $t->from_cents;
            $pairs[$k]['b'] += (int) $t->to_cents;
        }
        $rows = [];
        foreach ($pairs as $q) {
            $bInLender = (int) round($q['b'] * $this->factor($q['tc'], $q['fc'], $to));
            $rows[] = ['lender' => $co[$q['from']] ?? '?', 'borrower' => $co[$q['to']] ?? '?', 'open' => $q['n'], 'owed' => $q['a'], 'owes' => $q['b'], 'owes_lender' => $bInLender, 'diff' => $q['a'] - $bInLender, 'cur' => $q['fc'].' / '.$q['tc']];
        }

        return ['columns' => ['lender' => ['Owed to', 'text'], 'borrower' => ['Owed by', 'text'], 'open' => ['Open items', 'qty'], 'cur' => ['Currencies', 'text'], 'owed' => ['Receivable (lender currency)', 'money'], 'owes' => ['Payable (borrower currency)', 'money'], 'owes_lender' => ['Payable in lender currency', 'money'], 'diff' => ['Difference', 'money']], 'rows' => $rows,
            'note' => 'Open means not settled by '.$to.'. The first money column is in the lender\'s currency and the next two in the borrower\'s and the lender\'s; the difference is rate movement. Figures in this report are in each currency shown, not the group currency.'];
    }

    private function eliminationSchedule(array $p): array
    {
        [$from, $to] = $this->range($p);
        $x = $this->consolidate($from, $to, 'period');
        $rows = [];
        $tot = 0;
        foreach ($x['books'] as $b) {
            $line = ['company' => $b['company']->code];
            $sum = 0;
            foreach (self::IC as $k) {
                $id = ChartService::byKey($k)->id;
                $n = $b['rows'][$id] ?? 0;
                $line[$k] = $n;
                $sum += $n;
            }
            $rows[] = $line + ['net' => $sum];
            $tot += $sum;
        }
        $rows[] = ['company' => 'Group', 'ic_receivable' => array_sum(array_column($rows, 'ic_receivable')), 'ic_payable' => array_sum(array_column($rows, 'ic_payable')), 'ic_income' => array_sum(array_column($rows, 'ic_income')), 'ic_expense' => array_sum(array_column($rows, 'ic_expense')), 'net' => $tot];

        return ['columns' => ['company' => ['Company', 'text'], 'ic_receivable' => ['Due from group (debit)', 'money'], 'ic_payable' => ['Due to group (credit)', 'money'], 'ic_income' => ['Intercompany income (credit)', 'money'], 'ic_expense' => ['Intercompany charges (debit)', 'money'], 'net' => ['Net', 'money']], 'rows' => $rows,
            'note' => 'Debits are positive and credits negative. A net that is not zero is a difference between what one company recorded and what the other did (usually a rate movement); it is kept in the translation reserve.'];
    }

    private function companyComparison(array $p): array
    {
        [$from, $to] = $this->range($p);
        $x = $this->consolidate($from, $to, 'period');
        $icIds = array_keys($x['ic']);
        $rows = [];
        $all = 0;
        foreach ($x['books'] as $b) {
            $rev = $exp = 0;
            foreach ($x['accounts'] as $a) {
                if (in_array($a->id, $icIds, true)) {
                    continue;
                }
                $n = $b['rows'][$a->id] ?? 0;
                if ($a->type === 'revenue') {
                    $rev += -$n;
                } elseif ($a->type === 'expense') {
                    $exp += $n;
                }
            }
            $rows[] = ['company' => $b['company']->code.' '.$b['company']->name, 'cur' => $b['company']->currency, 'revenue' => $rev, 'expenses' => $exp, 'profit' => $rev - $exp];
            $all += $rev;
        }
        foreach ($rows as &$r) {
            $r['share'] = $all > 0 ? round($r['revenue'] / $all * 100, 1) : 0;
        }

        return ['columns' => ['company' => ['Company', 'text'], 'cur' => ['Own currency', 'text'], 'revenue' => ['Revenue', 'money'], 'expenses' => ['Expenses', 'money'], 'profit' => ['Profit', 'money'], 'share' => ['Share of group revenue', 'pct']], 'rows' => $rows, 'note' => 'Outside the group only: intercompany income and charges are left out.'];
    }

    private function ratesUsed(array $p): array
    {
        [$from, $to] = $this->range($p);
        $g = $this->group();
        $rows = [];
        foreach ($this->companies() as $c) {
            $close = $this->factor($c->currency, $g, $to);
            $open = $this->factor($c->currency, $g, $from);
            $mf = (int) (Currency::find($c->currency)?->minor_units ?? 2);
            $mt = (int) (Currency::find($g)?->minor_units ?? 2);
            $scale = 10 ** ($mf - $mt);
            $rows[] = ['company' => $c->code, 'cur' => $c->currency.' to '.$g, 'opening' => number_format($open * $scale, 6), 'closing' => number_format($close * $scale, 6), 'average' => number_format((($open + $close) / 2) * $scale, 6)];
        }

        return ['columns' => ['company' => ['Company', 'text'], 'cur' => ['Currency', 'text'], 'opening' => ['Rate on '.$from, 'text'], 'closing' => ['Rate on '.$to.' (closing)', 'text'], 'average' => ['Average', 'text']], 'rows' => $rows, 'note' => 'Each rate is what 1 unit of the company currency is worth in the group currency.'];
    }
}
