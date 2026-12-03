<?php

namespace App\Services;

use App\Models\TaxCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Tax and compliance reports. Delegated to by FinanceReportService. Money is in cents. */
class TaxReportService
{
    public const TYPES = [
        'vat_return' => ['VAT return', 'Output tax on sales, input tax on approved supplier invoices, and the net payable for the period.', ['site', 'from', 'to'], 'accounting.view', 'tax'],
        'tax_reconciliation' => ['Tax reconciliation', 'Tax on sales and on supplier invoices against what the ledger holds on the VAT accounts for the same period, with the difference.', ['site', 'from', 'to'], 'accounting.view', 'tax'],
        'withholding_tax' => ['Withholding tax', 'Tax withheld from supplier invoices in the period, per supplier, with the supplier tax PIN.', ['site', 'from', 'to'], 'accounting.view', 'tax'],
        'tax_exemptions' => ['Tax exemptions', 'Supplier invoices from VAT-exempt suppliers, and sales receipts carrying no tax.', ['site', 'from', 'to'], 'accounting.view', 'tax'],
        'etims_status' => ['eTIMS submission status', 'Every approved or paid supplier invoice in the period and whether it has been reported to eTIMS, with the receipt reference or the error.', ['site', 'from', 'to'], 'accounting.view', 'tax'],
        'corporate_tax_estimate' => ['Corporate tax estimate', 'Profit from the ledger for the period times the corporate tax rate. An estimate: it ignores tax adjustments.', ['site', 'from', 'to'], 'accounting.view', 'tax'],
    ];

    private function sites(User $u, array $p): ?array
    {
        $one = isset($p['site']) && $p['site'] !== '' ? (int) $p['site'] : null;
        if ($one) {
            abort_unless($u->canSeeSite($one), 403, 'That site is not available to you.');

            return [$one];
        }

        return $u->siteIds();
    }

    private function date(array $p, string $key, string $default): string
    {
        $v = (string) ($p[$key] ?? '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : $default;
    }

    private function range(array $p): array
    {
        $from = $this->date($p, 'from', now()->startOfMonth()->toDateString());
        $to = $this->date($p, 'to', now()->toDateString());
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => 'The start date is after the end date.']);
        }

        return [$from, $to];
    }

    public function run(User $u, string $type, array $p): array
    {
        return $this->{lcfirst(str_replace('_', '', ucwords($type, '_')))}($u, $p);
    }

    /** Net movement (credit minus debit, or the reverse) of the accounts with a system key, from posted journals. */
    private function ledger(?array $sites, string $key, string $from, string $to): int
    {
        return (int) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')
            ->where('journal_entries.status', 'posted')->where('gl_accounts.system_key', $key)->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)
            ->when($sites !== null, fn ($q) => $q->whereIn('journal_lines.site_id', $sites))->sum(DB::raw('journal_lines.credit_cents - journal_lines.debit_cents'));
    }

    private function vatReturn(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $v = app(TaxService::class)->vat($this->sites($u, $p), $from, $to);
        $rows = [
            ['line' => 'Taxable sales (before tax)', 'base' => $v['output_taxable'], 'tax' => null],
            ['line' => 'Output tax (on sales)', 'base' => null, 'tax' => $v['output_tax']],
            ['line' => 'Taxable purchases (approved supplier invoices)', 'base' => $v['input_taxable'], 'tax' => null],
            ['line' => 'Input tax (on purchases)', 'base' => null, 'tax' => $v['input_tax']],
            ['line' => 'VAT payable (output less input; negative = refundable)', 'base' => null, 'tax' => $v['output_tax'] - $v['input_tax']],
            ['line' => 'Withholding tax deducted from suppliers', 'base' => null, 'tax' => $v['wht']],
        ];

        return ['columns' => ['line' => ['Line', 'text'], 'base' => ['Amount before tax', 'money'], 'tax' => ['Tax', 'money']], 'rows' => $rows, 'note' => "Period $from to $to. Sales tax is what the tills recorded; input tax is stamped on each supplier invoice from its VAT code."];
    }

    private function taxReconciliation(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $v = app(TaxService::class)->vat($sites, $from, $to);
        $glOut = $this->ledger($sites, 'vat_out', $from, $to);
        $glIn = -$this->ledger($sites, 'vat_in', $from, $to);
        $rows = [
            ['item' => 'Output tax', 'source' => $v['output_tax'], 'ledger' => $glOut, 'diff' => $v['output_tax'] - $glOut],
            ['item' => 'Input tax', 'source' => $v['input_tax'], 'ledger' => $glIn, 'diff' => $v['input_tax'] - $glIn],
        ];

        return ['columns' => ['item' => ['Tax', 'text'], 'source' => ['Per sales and invoices', 'money'], 'ledger' => ['Per ledger', 'money'], 'diff' => ['Difference', 'money']], 'rows' => $rows,
            'note' => 'A difference on output tax usually means sales are not yet posted to the ledger. Supplier invoices are posted to the ledger without splitting their VAT, so input tax will differ until you book it by journal.'];
    }

    private function withholdingTax(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $rows = DB::table('supplier_invoices as i')->join('suppliers as s', 's.id', '=', 'i.supplier_id')->whereIn('i.status', ['approved', 'paid'])->where('i.wht_cents', '>', 0)
            ->whereDate('i.invoice_date', '>=', $from)->whereDate('i.invoice_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('i.site_id', $sites))
            ->groupBy('s.id', 's.name', 's.tax_pin')->orderBy('s.name')->selectRaw('s.name, s.tax_pin, count(*) as n, sum(i.taxable_cents) as base, sum(i.wht_cents) as wht')->get()
            ->map(fn ($r) => ['supplier' => $r->name, 'pin' => $r->tax_pin ?: 'Missing', 'invoices' => (int) $r->n, 'base' => (int) $r->base, 'wht' => (int) $r->wht])->all();

        return ['columns' => ['supplier' => ['Supplier', 'text'], 'pin' => ['Tax PIN', 'text'], 'invoices' => ['Invoices', 'qty'], 'base' => ['Amount before tax', 'money'], 'wht' => ['Tax withheld', 'money']], 'rows' => $rows, 'note' => 'Withholding is set from the withholding code on the supplier.'];
    }

    private function taxExemptions(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $rows = DB::table('supplier_invoices as i')->join('suppliers as s', 's.id', '=', 'i.supplier_id')->where('s.vat_exempt', true)->whereIn('i.status', ['approved', 'paid'])
            ->whereDate('i.invoice_date', '>=', $from)->whereDate('i.invoice_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('i.site_id', $sites))->orderBy('i.invoice_date')->get(['i.invoice_date', 's.name', 'i.invoice_no', 'i.stated_total_cents as total_cents'])
            ->map(fn ($r) => ['date' => $r->invoice_date, 'what' => 'Exempt supplier invoice', 'party' => $r->name, 'ref' => $r->invoice_no, 'amount' => (int) $r->total_cents])->all();
        $s = DB::table('sales')->where('status', 'closed')->where('tax_cents', 0)->where('total_cents', '>', 0)->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))
            ->selectRaw('business_date, count(*) as n, sum(total_cents) as t')->groupBy('business_date')->orderBy('business_date')->get();
        foreach ($s as $r) {
            $rows[] = ['date' => $r->business_date, 'what' => 'Sales with no tax', 'party' => (int) $r->n.' receipt(s)', 'ref' => '', 'amount' => (int) $r->t];
        }

        return ['columns' => ['date' => ['Date', 'date'], 'what' => ['What', 'text'], 'party' => ['Supplier or receipts', 'text'], 'ref' => ['Reference', 'text'], 'amount' => ['Amount', 'money']], 'rows' => $rows, 'note' => ''];
    }

    private function etimsStatus(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $rows = DB::table('supplier_invoices as i')->join('suppliers as s', 's.id', '=', 'i.supplier_id')->leftJoin('etims_submissions as e', 'e.supplier_invoice_id', '=', 'i.id')->whereIn('i.status', ['approved', 'paid'])
            ->whereDate('i.invoice_date', '>=', $from)->whereDate('i.invoice_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('i.site_id', $sites))->orderBy('i.invoice_date')
            ->get(['i.invoice_date', 's.name', 's.tax_pin', 'i.invoice_no', 'i.stated_total_cents as total_cents', 'e.status', 'e.attempts', 'e.receipt_ref', 'e.error'])
            ->map(fn ($r) => ['date' => $r->invoice_date, 'supplier' => $r->name, 'pin' => $r->tax_pin ?: 'Missing', 'ref' => $r->invoice_no, 'amount' => (int) $r->total_cents, 'status' => $r->status ?: 'not sent', 'attempts' => (int) $r->attempts, 'receipt' => $r->receipt_ref ?: ($r->error ?: '')])->all();

        return ['columns' => ['date' => ['Invoice date', 'date'], 'supplier' => ['Supplier', 'text'], 'pin' => ['Tax PIN', 'text'], 'ref' => ['Invoice', 'text'], 'amount' => ['Total', 'money'], 'status' => ['eTIMS', 'text'], 'attempts' => ['Attempts', 'qty'], 'receipt' => ['Receipt or error', 'text']], 'rows' => $rows, 'note' => ''];
    }

    private function corporateTaxEstimate(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $by = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')->where('journal_entries.status', 'posted')
            ->whereIn('gl_accounts.type', ['revenue', 'expense'])->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('journal_lines.site_id', $sites))
            ->groupBy('gl_accounts.type')->selectRaw('gl_accounts.type as t, sum(journal_lines.credit_cents - journal_lines.debit_cents) as v')->pluck('v', 't');
        $rev = (int) ($by['revenue'] ?? 0);
        $exp = -(int) ($by['expense'] ?? 0);
        $profit = $rev - $exp;
        $rate = (float) (TaxCode::where('code', 'CIT30')->value('rate_pct') ?? 30);
        $tax = $profit > 0 ? (int) round($profit * $rate / 100) : 0;
        $rows = [['line' => 'Revenue', 'amount' => $rev], ['line' => 'Expenses', 'amount' => $exp], ['line' => 'Profit before tax', 'amount' => $profit], ['line' => 'Corporate tax at '.rtrim(rtrim(number_format($rate, 3), '0'), '.').'%', 'amount' => $tax]];

        return ['columns' => ['line' => ['Line', 'text'], 'amount' => ['Amount', 'money']], 'rows' => $rows, 'note' => 'An estimate from the ledger. It makes no allowance for non-deductible costs, capital allowances or losses brought forward. The rate is the CIT30 code.'];
    }
}
