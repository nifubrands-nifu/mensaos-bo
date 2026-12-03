<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\TaxCode;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The configurable tax engine: tax codes (VAT, withholding, corporate, payroll, exemptions), the tax on each supplier invoice (VAT inside the stated total,
 * withholding to keep back), and the sums the returns and reconciliations use. Prices are taken as including VAT unless the supplier is exempt.
 */
class TaxService
{
    public const KINDS = ['vat' => 'VAT', 'wht' => 'Withholding tax', 'corporate' => 'Corporate tax', 'payroll' => 'Payroll tax', 'other' => 'Other'];

    /** Starting codes; rates are the usual Kenyan ones and are yours to change. */
    private const DEFAULTS = [
        ['VAT16', 'VAT standard rate', 'vat', 16, false, 'both'], ['VAT0', 'VAT zero-rated', 'vat', 0, false, 'both'], ['VATEX', 'VAT exempt', 'vat', 0, true, 'both'],
        ['WHT5', 'Withholding tax 5%', 'wht', 5, false, 'purchases'], ['WHT10', 'Withholding tax 10%', 'wht', 10, false, 'purchases'], ['CIT30', 'Corporate income tax', 'corporate', 30, false, 'both'],
    ];

    public function seed(): void
    {
        foreach (self::DEFAULTS as [$code, $name, $kind, $rate, $exempt, $applies]) {
            TaxCode::firstOrCreate(['code' => $code], ['name' => $name, 'kind' => $kind, 'rate_pct' => $rate, 'exempt' => $exempt, 'applies_to' => $applies, 'is_active' => true]);
        }
    }

    public function vatRate(): float
    {
        $v = Setting::get('vat_rate_pct');

        return is_numeric($v) ? (float) $v : (float) (TaxCode::where('code', 'VAT16')->value('rate_pct') ?? 16);
    }

    public function save(User $by, ?TaxCode $c, array $in): TaxCode
    {
        if (! $by->allows('accounting.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $code = strtoupper(trim((string) ($in['code'] ?? $c?->code)));
        $name = trim((string) ($in['name'] ?? ''));
        $kind = (string) ($in['kind'] ?? $c?->kind);
        $rate = $in['rate_pct'] ?? '';
        $err = [];
        if (! preg_match('/^[A-Z0-9._-]{1,20}$/', $code)) {
            $err['code'] = 'Use a short code of letters and digits.';
        } elseif (TaxCode::where('code', $code)->when($c, fn ($q) => $q->where('id', '!=', $c->id))->exists()) {
            $err['code'] = 'That code is already used.';
        }
        if ($name === '' || mb_strlen($name) > 100) {
            $err['name'] = 'Give it a name.';
        }
        if (! isset(self::KINDS[$kind])) {
            $err['kind'] = 'Choose a kind.';
        }
        if (! is_numeric($rate) || (float) $rate < 0 || (float) $rate > 100) {
            $err['rate_pct'] = 'The rate is a percentage from 0 to 100.';
        }
        if ($err) {
            throw ValidationException::withMessages($err);
        }
        $exempt = (bool) ($in['exempt'] ?? false);
        $data = ['code' => $code, 'name' => $name, 'kind' => $kind, 'rate_pct' => $exempt ? 0 : round((float) $rate, 3), 'exempt' => $exempt, 'applies_to' => in_array($in['applies_to'] ?? 'both', ['sales', 'purchases', 'both'], true) ? $in['applies_to'] : 'both', 'is_active' => (bool) ($in['is_active'] ?? true)];
        $before = $c?->only(array_keys($data));
        $c = $c ? tap($c)->update($data) : TaxCode::create($data);
        Audit::record($before ? 'tax_code.update' : 'tax_code.create', 'tax_code', $c->id, $before, $data);

        return $c;
    }

    /** Work out and store the VAT inside an invoice and any withholding. */
    public function stampInvoice(SupplierInvoice $inv): SupplierInvoice
    {
        $s = Supplier::find($inv->supplier_id);
        $total = (int) $inv->stated_total_cents;
        $rate = $s && $s->vat_exempt ? 0.0 : $this->vatRate();
        $taxable = $rate > 0 ? (int) round($total / (1 + $rate / 100)) : $total;
        $wht = 0;
        if ($s && $s->wht_code_id && ($w = TaxCode::find($s->wht_code_id)) && $w->is_active && ! $w->exempt) {
            $wht = (int) round($taxable * (float) $w->rate_pct / 100);
        }
        $inv->update(['taxable_cents' => $taxable, 'tax_cents' => $total - $taxable, 'wht_cents' => $wht, 'tax_rate_pct' => $rate]);

        return $inv;
    }

    /** Stamp every invoice that has none yet (older invoices). */
    public function backfill(): int
    {
        $n = 0;
        foreach (SupplierInvoice::where('taxable_cents', 0)->where('stated_total_cents', '>', 0)->limit(2000)->get() as $inv) {
            $this->stampInvoice($inv);
            $n++;
        }

        return $n;
    }

    /** @return array{output_taxable: int, output_tax: int, input_taxable: int, input_tax: int, wht: int} */
    public function vat(?array $sites, string $from, string $to): array
    {
        $o = DB::table('sales')->where('status', 'closed')->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))
            ->selectRaw('coalesce(sum(total_cents - tax_cents - fee_cents), 0) as net, coalesce(sum(tax_cents), 0) as tax')->first();
        $i = DB::table('supplier_invoices')->whereIn('status', ['approved', 'paid'])->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))
            ->selectRaw('coalesce(sum(taxable_cents), 0) as net, coalesce(sum(tax_cents), 0) as tax, coalesce(sum(wht_cents), 0) as wht')->first();

        return ['output_taxable' => (int) $o->net, 'output_tax' => (int) $o->tax, 'input_taxable' => (int) $i->net, 'input_tax' => (int) $i->tax, 'wht' => (int) $i->wht];
    }
}
