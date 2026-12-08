<?php

namespace App\Services;

use App\Models\EtimsSubmission;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Reports approved supplier invoices (purchases) to KRA eTIMS through the OSCU/VSCU gateway at the URL in Settings. Settings: etims_enabled, etims_url,
 * etims_tin (the business PIN), etims_branch (branch id, default 00), etims_cmc_key (stored encrypted), etims_item_class (the item classification code
 * your KRA registration uses). The field mapping follows KRA's purchase-save message; check it against your own KRA sandbox before going live.
 */
class EtimsService
{
    public function enabled(): bool
    {
        return (bool) Setting::get('etims_enabled') && (string) Setting::get('etims_url') !== '' && (string) Setting::get('etims_tin') !== '';
    }

    /** Sales and purchases are sent as they happen unless this is switched off on the Tax and eTIMS page. */
    public function auto(): bool
    {
        return (string) Setting::get('etims_auto') !== '0';
    }

    /** Report a just-approved purchase. A refusal is kept on the submission for a second try; it never stops the approval. */
    public function autoReport(User $by, SupplierInvoice $inv): void
    {
        if (! $this->enabled() || ! $this->auto()) {
            return;
        }
        try {
            $this->submit($by, $inv, true);
        } catch (\Throwable $e) {
            Audit::record('etims.auto_skipped', 'supplier_invoice', $inv->id, null, null, mb_substr($e->getMessage(), 0, 200), $inv->site_id);
        }
    }

    public function saveSettings(User $by, array $in): void
    {
        if (! $by->allows('accounting.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $url = trim((string) ($in['etims_url'] ?? ''));
        if ($url !== '' && ! preg_match('#^https?://[^\s]+$#i', $url)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['etims_url' => 'Enter the gateway address starting with https://.']);
        }
        Setting::put('etims_enabled', ! empty($in['etims_enabled']) ? 1 : 0);
        Setting::put('etims_auto', ! empty($in['etims_auto']) ? 1 : 0);
        Setting::put('etims_url', rtrim($url, '/'));
        Setting::put('etims_tin', strtoupper(trim((string) ($in['etims_tin'] ?? ''))));
        Setting::put('etims_branch', trim((string) ($in['etims_branch'] ?? '')) ?: '00');
        Setting::put('etims_item_class', trim((string) ($in['etims_item_class'] ?? '')));
        if (trim((string) ($in['etims_cmc_key'] ?? '')) !== '') {
            Setting::put('etims_cmc_key', Crypt::encryptString(trim((string) $in['etims_cmc_key'])));
        }
        Audit::record('etims.settings', 'setting', 'etims', null, ['enabled' => ! empty($in['etims_enabled']), 'url' => $url]);
    }

    /** The purchase message for an invoice. @return array<string, mixed> */
    public function payload(SupplierInvoice $inv): array
    {
        $s = Supplier::findOrFail($inv->supplier_id);
        $class = (string) Setting::get('etims_item_class');
        $rate = (float) ($inv->tax_rate_pct ?? 0);
        $taxTy = $s->vat_exempt ? 'A' : ($rate > 0 ? 'B' : 'C');
        $lines = DB::table('supplier_invoice_lines as l')->join('purchase_order_lines as pl', 'pl.id', '=', 'l.purchase_order_line_id')->join('stock_items as it', 'it.id', '=', 'pl.stock_item_id')->where('l.supplier_invoice_id', $inv->id)
            ->get(['it.code', 'it.name', 'it.unit', 'l.qty', 'l.unit_cost_cents']);
        $items = [];
        foreach ($lines as $i => $l) {
            $gross = (int) round((float) $l->qty * (int) $l->unit_cost_cents);
            $net = $rate > 0 ? (int) round($gross / (1 + $rate / 100)) : $gross;
            $items[] = ['itemSeq' => $i + 1, 'itemCd' => $l->code, 'itemClsCd' => $class, 'itemNm' => $l->name, 'pkgUnitCd' => 'NT', 'pkg' => 1, 'qtyUnitCd' => 'U', 'qty' => (float) $l->qty, 'prc' => round((int) $l->unit_cost_cents / 100, 2), 'splyAmt' => round($gross / 100, 2),
                'dcRt' => 0, 'dcAmt' => 0, 'taxTyCd' => $taxTy, 'taxblAmt' => round($net / 100, 2), 'taxAmt' => round(($gross - $net) / 100, 2), 'totAmt' => round($gross / 100, 2)];
        }
        $m = fn (int $c) => round($c / 100, 2);

        return ['tin' => (string) Setting::get('etims_tin'), 'bhfId' => (string) (Setting::get('etims_branch') ?: '00'), 'invcNo' => $inv->id, 'orgInvcNo' => 0, 'spplrTin' => (string) $s->tax_pin, 'spplrBhfId' => '00', 'spplrNm' => $s->name, 'spplrInvcNo' => $inv->invoice_no,
            'remark' => $inv->supplier_cu_no ? 'Supplier eTIMS invoice '.$inv->supplier_cu_no : null, 'regTyCd' => 'M', 'pchsTyCd' => 'N', 'rcptTyCd' => 'P', 'pmtTyCd' => '01', 'pchsSttsCd' => '02', 'pchsDt' => $inv->invoice_date->format('Ymd'), 'cfmDt' => now()->format('YmdHis'), 'totItemCnt' => count($items),
            'taxblAmtA' => $taxTy === 'A' ? $m($inv->taxable_cents) : 0, 'taxblAmtB' => $taxTy === 'B' ? $m($inv->taxable_cents) : 0, 'taxblAmtC' => $taxTy === 'C' ? $m($inv->taxable_cents) : 0, 'taxAmtB' => $taxTy === 'B' ? $m($inv->tax_cents) : 0,
            'totTaxblAmt' => $m($inv->taxable_cents), 'totTaxAmt' => $m($inv->tax_cents), 'totAmt' => $m($inv->stated_total_cents), 'regrNm' => 'MensaOS', 'modrNm' => 'MensaOS', 'itemList' => $items];
    }

    /** Send one invoice. A KRA refusal or a network error is recorded on the submission, and the invoice can be sent again after fixing it. */
    public function submit(User $by, SupplierInvoice $inv, bool $auto = false): EtimsSubmission
    {
        if (! $auto && ! $by->allows('accounting.manage') && ! $by->allows('purchasing.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if (! $this->enabled()) {
            throw new ApiError('eTIMS is not set up. Enter the gateway address and your PIN in the tax settings first.', 'BAD_STATE', 409);
        }
        if (! in_array($inv->status, ['approved', 'paid'], true)) {
            throw new ApiError('Only an approved invoice is reported to eTIMS.', 'BAD_STATE', 409);
        }
        $sub = EtimsSubmission::firstOrNew(['supplier_invoice_id' => $inv->id]);
        if ($sub->status === 'accepted') {
            return $sub;
        }
        $s = Supplier::findOrFail($inv->supplier_id);
        if (! preg_match('/^[A-Z][0-9]{9}[A-Z]$/', strtoupper((string) $s->tax_pin))) {
            throw new ApiError('Enter the supplier\'s tax PIN (like P051234567X) on the supplier first.', 'BAD_STATE', 409);
        }
        if ((string) Setting::get('etims_item_class') === '') {
            throw new ApiError('Set the item classification code in the eTIMS settings first.', 'BAD_STATE', 409);
        }
        if ((int) $inv->taxable_cents === 0) {
            app(TaxService::class)->stampInvoice($inv);
            $inv->refresh();
        }
        $payload = $this->payload($inv);
        $sub->fill(['request' => $payload, 'attempts' => (int) $sub->attempts + 1, 'submitted_by' => $by->id, 'submitted_at' => now()]);
        try {
            $key = (string) Setting::get('etims_cmc_key');
            $res = Http::timeout(25)->acceptJson()->withHeaders(['tin' => $payload['tin'], 'bhfId' => $payload['bhfId'], 'cmcKey' => $key !== '' ? Crypt::decryptString($key) : ''])->post(Setting::get('etims_url').'/insertTrnsPurchase', $payload);
            $body = $res->json() ?? [];
            $ok = $res->successful() && (string) ($body['resultCd'] ?? '') === '000';
            $sub->fill(['status' => $ok ? 'accepted' : 'rejected', 'response' => $body, 'error' => $ok ? null : mb_substr((string) ($body['resultMsg'] ?? 'HTTP '.$res->status()), 0, 255),
                'cu_invoice_no' => $body['data']['rcptNo'] ?? $body['data']['invcNo'] ?? $sub->cu_invoice_no, 'receipt_ref' => $body['data']['sdcId'] ?? null]);
        } catch (\Throwable $e) {
            $sub->fill(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 255)]);
        }
        $sub->save();
        Audit::record('etims.submit', 'supplier_invoice', $inv->id, null, ['status' => $sub->status, 'attempts' => $sub->attempts], $sub->error, $inv->site_id);

        return $sub;
    }
}
