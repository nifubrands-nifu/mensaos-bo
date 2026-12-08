<?php

namespace App\Services;

use App\Models\ArCreditNote;
use App\Models\ArInvoice;
use App\Models\CorporateAccount;
use App\Models\Customer;
use App\Models\EtimsEvent;
use App\Models\EventInvoice;
use App\Models\SalesRecord;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * eTIMS events for what the Back Office sells. Each document that is a sale produces ONE sale event (reported to KRA), each payment on it produces a
 * payment event (logged against the sale and shown on the payment receipt: KRA has no separate payment message, so nothing is sent twice), and a credit
 * note or void produces a credit-note event (reported to KRA as a refund of the original). Deposits never produce an event: a deposit is money held
 * for a sale that is not complete yet, and the sale is reported once it is fully paid (or, on a credit invoice, when the invoice is issued).
 *
 * An event is always saved. If eTIMS is switched on it is sent at once; if KRA or the network refuses, the event stays on the Tax and eTIMS page to
 * send again. Reporting never stops a sale or a payment. Field names follow KRA's sales message: test them against your KRA sandbox before going live.
 */
class EtimsSales
{
    public function __construct(private readonly EtimsService $etims) {}

    /** Save the event and send it when eTIMS is on. Never throws. */
    public function report(string $kind, string $docType, int $docId, string $ref = '', ?int $siteId = null, int $amount = 0, ?User $by = null): ?EtimsEvent
    {
        try {
            $ev = EtimsEvent::firstOrCreate(['kind' => $kind, 'doc_type' => $docType, 'doc_id' => $docId, 'ref' => $ref],
                ['site_id' => $siteId, 'amount_cents' => $amount, 'status' => $kind === 'payment' ? 'recorded' : 'pending', 'created_by' => $by?->id]);
            if ($ev->kind !== 'payment' && in_array($ev->status, ['pending', 'rejected', 'error'], true) && $this->etims->enabled() && $this->etims->auto()) {
                $id = $ev->id;
                DB::afterCommit(function () use ($id) {   // after the sale or payment is safely saved: a slow KRA never holds the transaction open
                    try {
                        $this->send(EtimsEvent::findOrFail($id));
                    } catch (\Throwable $e) {
                        report($e);
                    }
                });
            }

            return $ev->refresh();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** A document was voided: take it back at KRA if KRA has it, otherwise just cancel the waiting event so it is never sent. */
    public function voided(string $docType, int $docId, ?int $siteId = null, int $amount = 0, ?User $by = null): void
    {
        try {
            $sale = EtimsEvent::where('kind', 'sale')->where('doc_type', $docType)->where('doc_id', $docId)->first();
            if (! $sale) {
                return;
            }
            if ($sale->status === 'accepted') {
                $this->report('credit_note', $docType, $docId, 'void', $siteId, $amount, $by);
            } else {
                $sale->update(['status' => 'cancelled', 'error' => 'Voided before it was reported.']);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The KRA invoice number of a document's sale event, if it has been accepted. */
    public function cuNumber(string $docType, int $docId): ?string
    {
        return EtimsEvent::where('kind', 'sale')->where('doc_type', $docType)->where('doc_id', $docId)->where('status', 'accepted')->value('cu_invoice_no');
    }

    public function stateOf(string $docType, int $docId): string
    {
        $e = EtimsEvent::where('kind', 'sale')->where('doc_type', $docType)->where('doc_id', $docId)->first();

        return $e ? $e->status : 'not reported';
    }

    /** Send every event that is waiting or failed. @return array{sent: int, failed: int} */
    public function sendPending(): array
    {
        $sent = $failed = 0;
        foreach (EtimsEvent::whereIn('status', ['pending', 'rejected', 'error'])->where('kind', '!=', 'payment')->orderBy('id')->limit(100)->get() as $ev) {
            $this->send($ev)->status === 'accepted' ? $sent++ : $failed++;
        }

        return compact('sent', 'failed');
    }

    public function send(EtimsEvent $ev): EtimsEvent
    {
        if (! $this->etims->enabled() || $ev->kind === 'payment' || $ev->status === 'accepted') {
            return $ev;
        }
        try {
            $payload = $this->payload($ev);
        } catch (\Throwable $e) {
            $ev->update(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 255), 'attempts' => $ev->attempts + 1]);

            return $ev;
        }
        $ev->fill(['request' => $payload, 'attempts' => $ev->attempts + 1, 'submitted_at' => now()]);
        try {
            $key = (string) Setting::get('etims_cmc_key');
            $res = Http::timeout(25)->acceptJson()->withHeaders(['tin' => $payload['tin'], 'bhfId' => $payload['bhfId'], 'cmcKey' => $key !== '' ? Crypt::decryptString($key) : ''])->post(Setting::get('etims_url').'/saveTrnsSalesOsdc', $payload);
            $body = $res->json() ?? [];
            $ok = $res->successful() && (string) ($body['resultCd'] ?? '') === '000';
            $ev->fill(['status' => $ok ? 'accepted' : 'rejected', 'response' => $body, 'error' => $ok ? null : mb_substr((string) ($body['resultMsg'] ?? 'HTTP '.$res->status()), 0, 255),
                'cu_invoice_no' => $body['data']['rcptNo'] ?? $body['data']['curRcptNo'] ?? $ev->cu_invoice_no, 'receipt_ref' => $body['data']['sdcId'] ?? $body['data']['intrlData'] ?? null]);
        } catch (\Throwable $e) {
            $ev->fill(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 255)]);
        }
        $ev->save();
        Audit::record('etims.sale', $ev->doc_type, $ev->doc_id, null, ['kind' => $ev->kind, 'status' => $ev->status, 'attempts' => $ev->attempts], $ev->error, $ev->site_id);

        return $ev;
    }

    /** One running invoice number for the whole business, handed out the first time an event is sent. */
    private function invcNo(EtimsEvent $ev): int
    {
        return DB::transaction(function () use ($ev) {
            $fresh = EtimsEvent::lockForUpdate()->find($ev->id);
            if ($fresh->invc_no) {
                return (int) $fresh->invc_no;
            }
            $n = (int) EtimsEvent::lockForUpdate()->max('invc_no') + 1;
            $fresh->update(['invc_no' => $n]);
            $ev->invc_no = $n;

            return $n;
        });
    }

    /** @return array<string, mixed> */
    public function payload(EtimsEvent $ev): array
    {
        $isRefund = $ev->kind === 'credit_note';
        $d = $isRefund ? $this->creditDoc($ev) : $this->saleDoc($ev->doc_type, $ev->doc_id);
        $class = (string) Setting::get('etims_item_class');
        if ($class === '') {
            throw new \RuntimeException('Set the item classification code in the eTIMS settings first.');
        }
        $m = fn (int $c) => round($c / 100, 2);
        $items = [];
        $tx = ['A' => [0, 0], 'B' => [0, 0], 'C' => [0, 0], 'D' => [0, 0], 'E' => [0, 0]];   // taxable amount, tax amount per KRA tax type
        foreach ($d['lines'] as $i => $l) {
            $ty = $this->taxType((float) $l['pct']);
            $gross = (int) $l['net'] + (int) $l['tax'];
            $tx[$ty][0] += (int) $l['net'];
            $tx[$ty][1] += (int) $l['tax'];
            $qty = max(0.001, (float) $l['qty']);
            $items[] = ['itemSeq' => $i + 1, 'itemCd' => 'SRV'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT), 'itemClsCd' => $class, 'itemNm' => mb_substr((string) $l['name'], 0, 100), 'pkgUnitCd' => 'NT', 'pkg' => 1, 'qtyUnitCd' => 'U', 'qty' => $qty,
                'prc' => round(($gross / 100) / $qty, 2), 'splyAmt' => $m($gross), 'dcRt' => 0, 'dcAmt' => 0, 'taxTyCd' => $ty, 'taxblAmt' => $m((int) $l['net']), 'taxAmt' => $m((int) $l['tax']), 'totAmt' => $m($gross)];
        }
        $sum = fn (int $k) => array_sum(array_column($tx, $k));
        $now = now();
        $p = ['tin' => (string) Setting::get('etims_tin'), 'bhfId' => (string) (Setting::get('etims_branch') ?: '00'), 'invcNo' => $this->invcNo($ev), 'orgInvcNo' => 0, 'custTin' => $d['cust_tin'] ?: null, 'custNm' => $d['cust_name'] ?: null,
            'salesTyCd' => 'N', 'rcptTyCd' => $isRefund ? 'R' : 'S', 'pmtTyCd' => $d['pay'], 'salesSttsCd' => '02', 'cfmDt' => $now->format('YmdHis'), 'salesDt' => str_replace('-', '', $d['date']), 'stockRlsDt' => null, 'cnclReqDt' => null, 'cnclDt' => null,
            'rfdDt' => $isRefund ? $now->format('YmdHis') : null, 'rfdRsnCd' => $isRefund ? '06' : null, 'totItemCnt' => count($items)];
        foreach (['A' => 0, 'B' => 16, 'C' => 0, 'D' => 0, 'E' => 8] as $k => $rate) {
            $p["taxblAmt$k"] = $m($tx[$k][0]);
            $p["taxRt$k"] = $rate;
            $p["taxAmt$k"] = $m($tx[$k][1]);
        }
        $p += ['totTaxblAmt' => $m($sum(0)), 'totTaxAmt' => $m($sum(1)), 'totAmt' => $m($sum(0) + $sum(1)), 'prchrAcptcYn' => 'N', 'remark' => $d['ref'], 'regrId' => 'MensaOS', 'regrNm' => 'MensaOS', 'modrId' => 'MensaOS', 'modrNm' => 'MensaOS',
            'receipt' => ['custTin' => $d['cust_tin'] ?: null, 'custMblNo' => null, 'rptNo' => $ev->id, 'trdeNm' => null, 'adrs' => null, 'topMsg' => null, 'btmMsg' => null, 'prchrAcptcYn' => 'N'], 'itemList' => $items];
        if ($isRefund) {
            $orig = EtimsEvent::where('kind', 'sale')->where('doc_type', $d['orig_type'])->where('doc_id', $d['orig_id'])->first();
            if (! $orig || ! $orig->invc_no || $orig->status !== 'accepted') {
                throw new \RuntimeException('The original sale has not been accepted by eTIMS yet, so it cannot be refunded there. Send the sale first.');
            }
            $p['orgInvcNo'] = (int) $orig->invc_no;
        }

        return $p;
    }

    private function taxType(float $pct): string
    {
        return $pct >= 12 ? 'B' : ($pct >= 5 ? 'E' : 'C');
    }

    /** @return array{no: string, date: string, cust_name: string, cust_tin: ?string, pay: string, ref: ?string, lines: list<array<string, mixed>>} */
    public function saleDoc(string $type, int $id): array
    {
        if ($type === 'ar_invoice') {
            $i = ArInvoice::findOrFail($id);
            $a = CorporateAccount::findOrFail($i->corporate_account_id);

            return ['no' => (string) $i->number, 'date' => $i->issue_date->toDateString(), 'cust_name' => app(ArService::class)->customerName($a), 'cust_tin' => null, 'pay' => '02', 'ref' => $i->reference,
                'lines' => $i->lines()->get()->map(fn ($l) => ['name' => $l->description, 'qty' => (float) $l->qty, 'net' => (int) $l->net_cents, 'tax' => (int) $l->tax_cents, 'pct' => (float) $l->tax_pct])->all()];
        }
        if ($type === 'sales_record') {
            $r = SalesRecord::findOrFail($id);
            $last = DB::table('sales_receipts')->where('sales_record_id', $r->id)->orderByDesc('id')->value('method');
            $pay = $r->mode === 'credit' ? '02' : match ($last) { 'cash' => '01', 'mpesa' => '06', 'card' => '05', 'bank' => '04', default => '07' };

            return ['no' => $r->number, 'date' => $r->record_date->toDateString(), 'cust_name' => $r->customer_name, 'cust_tin' => $r->customer_pin ?: null, 'pay' => $pay, 'ref' => $r->notes ? mb_substr($r->notes, 0, 100) : null,
                'lines' => collect($r->lines)->map(fn ($l) => ['name' => $l['description'], 'qty' => (float) $l['qty'], 'net' => (int) $l['net_cents'], 'tax' => (int) $l['tax_cents'], 'pct' => (float) $l['tax_pct']])->all()];
        }
        if ($type === 'event_invoice') {
            $i = EventInvoice::findOrFail($id);
            $c = Customer::find($i->customer_id);

            return ['no' => $i->number, 'date' => $i->invoice_date->toDateString(), 'cust_name' => (string) ($c->legal_name ?: $c->display_name ?? ''), 'cust_tin' => null, 'pay' => (int) $i->charged_to_account_cents > 0 ? '03' : '01', 'ref' => null,
                'lines' => collect($i->lines)->map(fn ($l) => ['name' => $l['description'], 'qty' => (float) $l['qty'], 'net' => (int) $l['net_cents'], 'tax' => (int) $l['tax_cents'], 'pct' => ((int) $l['tax_bp']) / 100])->all()];
        }
        throw new \RuntimeException("eTIMS does not know the document type $type.");
    }

    /** @return array<string, mixed> */
    private function creditDoc(EtimsEvent $ev): array
    {
        if ($ev->doc_type === 'ar_credit_note') {
            $n = ArCreditNote::findOrFail($ev->doc_id);
            $inv = ArInvoice::findOrFail($n->ar_invoice_id);
            $d = $this->saleDoc('ar_invoice', $inv->id);
            $d['lines'] = collect($n->lines)->map(fn ($l) => ['name' => $l['description'] ?? 'Credit', 'qty' => (float) ($l['qty'] ?? 1), 'net' => (int) ($l['net_cents'] ?? 0), 'tax' => (int) ($l['tax_cents'] ?? 0),
                'pct' => (int) ($l['net_cents'] ?? 0) > 0 ? round(((int) ($l['tax_cents'] ?? 0)) / (int) $l['net_cents'] * 100, 1) : 0])->all();

            return $d + ['orig_type' => 'ar_invoice', 'orig_id' => $inv->id];
        }

        // a void: the whole of the original sale is taken back
        return $this->saleDoc($ev->doc_type, $ev->doc_id) + ['orig_type' => $ev->doc_type, 'orig_id' => $ev->doc_id];
    }
}
