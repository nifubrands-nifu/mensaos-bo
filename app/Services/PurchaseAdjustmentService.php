<?php

namespace App\Services;

use App\Models\GoodsReceipt;
use App\Models\PurchaseAdjustment;
use App\Models\PurchaseAdjustmentItem;
use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Transaction-level purchasing adjustments. A one-off line discount lowers what stock is received at (so every costing method
 * sees the discounted cost) but the standard price stays on the line and the item master is never touched. Invoice-level
 * adjustments (discount, self-pickup freight credit, rebate, delivery allowance) are separate, approvable records: those with
 * the "inventory" treatment are spread over the goods received as a (negative) landed cost, the rest are booked to their own
 * account. All money is whole cents.
 */
class PurchaseAdjustmentService
{
    /**
     * @return array{gross:int, discount:int, net:int, unit:int} cents for the whole line; unit = net per unit, rounded
     */
    public static function lineDiscount(float $qty, int $standardCents, ?string $type, mixed $value): array
    {
        $gross = (int) round($qty * $standardCents);
        if (! $type || $value === null || $value === '' || (float) $value <= 0) {
            return ['gross' => $gross, 'discount' => 0, 'net' => $gross, 'unit' => $standardCents];
        }
        if (! in_array($type, ['percent', 'fixed'], true) || ! is_numeric($value)) {
            throw ValidationException::withMessages(['lines' => 'Choose a discount type (percentage or fixed amount) and enter a number.']);
        }
        $d = $type === 'percent' ? (int) round($gross * (float) $value / 100) : (int) round((float) $value * 100);
        if ($type === 'percent' && (float) $value > 100) {
            throw ValidationException::withMessages(['lines' => 'A percentage discount cannot be more than 100.']);
        }
        if ($d > $gross) {
            throw ValidationException::withMessages(['lines' => 'A discount cannot be more than the amount of the line.']);
        }
        $net = $gross - $d;

        return ['gross' => $gross, 'discount' => $d, 'net' => $net, 'unit' => $qty > 0 ? (int) round($net / $qty) : 0];
    }

    /**
     * Validates the adjustment rows typed on an invoice. @param array<int, array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>> ready to store (amount signed), without invoice id
     */
    public function clean(User $by, SupplierInvoice|array $inv, array $rows, int $linesTotalCents): array
    {
        $supplierId = is_array($inv) ? (int) $inv['supplier_id'] : (int) $inv->supplier_id;
        $invoiceNo = is_array($inv) ? (string) $inv['invoice_no'] : (string) $inv->invoice_no;
        $out = [];
        $seen = [];
        $discountTotal = 0;
        foreach ($rows as $n => $r) {
            if (($r['adjustment_item_id'] ?? '') === '' && ($r['amount'] ?? '') === '') {
                continue;   // an empty form row
            }
            $label = 'Adjustment '.($n + 1).': ';
            $item = PurchaseAdjustmentItem::find((int) ($r['adjustment_item_id'] ?? 0));
            if (! $item || ! $item->is_active) {
                $this->fail('adjustments', $label.'choose an active adjustment item.');
            }
            if ($item->treatment === 'expense' && (! $item->account_key || ! $this->accountExists($item->account_key))) {
                $this->fail('adjustments', $label."{$item->name} has no valid account to post to. Fix it under Purchasing > Adjustment items.");
            }
            if (! is_numeric($r['amount'] ?? null) || (float) $r['amount'] == 0.0 || abs((float) $r['amount']) > 1000000000) {
                $this->fail('adjustments', $label.'enter the amount (not zero).');
            }
            $cents = (int) round(abs((float) $r['amount']) * 100);
            $cents = in_array($item->category, PurchaseAdjustmentItem::CREDITS, true) ? -$cents : ((float) $r['amount'] < 0 ? -$cents : $cents);
            if ($cents < 0 && ! config('backoffice.purchase_adjustments.allow_negative_lines', true)) {
                $this->fail('adjustments', $label.'negative adjustment lines are switched off.');
            }
            if ($item->category === 'discount') {
                $discountTotal += -$cents;
                if ($discountTotal > $linesTotalCents) {
                    $this->fail('adjustments', $label.'the discounts are more than the eligible lines of the invoice.');
                }
            }
            $ref = ($r['reference'] ?? '') !== '' ? mb_substr(trim((string) $r['reference']), 0, 80) : null;
            $key = sha1($supplierId.'|'.$invoiceNo.'|'.$item->id.'|'.$cents.'|'.($ref ?? ''));
            if (isset($seen[$key])) {
                $this->fail('adjustments', $label.'the same adjustment is on the invoice twice.');
            }
            $seen[$key] = true;
            $out[] = ['purchase_adjustment_item_id' => $item->id, 'description' => ($r['description'] ?? '') !== '' ? mb_substr(trim((string) $r['description']), 0, 255) : $item->name, 'amount_cents' => $cents,
                'reference' => $ref, 'remarks' => ($r['remarks'] ?? '') !== '' ? mb_substr(trim((string) $r['remarks']), 0, 255) : null, 'dedupe_key' => $key, 'created_by' => $by->id, 'approval_status' => $this->autoApproved($by, $cents) ? 'approved' : 'pending',
                'approved_by' => $this->autoApproved($by, $cents) ? $by->id : null, 'approved_at' => $this->autoApproved($by, $cents) ? now() : null];
        }

        return $out;
    }

    /** Approved at once when it is small, or when whoever entered it may approve and does not need a second person. */
    private function autoApproved(User $by, int $cents): bool
    {
        $small = (int) config('backoffice.purchase_adjustments.auto_approve_up_to_cents', 0);
        if ($small > 0 && abs($cents) <= $small) {
            return true;
        }

        return $by->allows('purchasing.approve') && ! Setting::needsSecond($by);
    }

    public function decide(User $by, PurchaseAdjustment $adj, string $decision, ?string $reason = null): PurchaseAdjustment
    {
        if (! $by->allows('purchasing.approve')) {
            throw new ApiError('You are not allowed to approve adjustments.', 'FORBIDDEN', 403);
        }
        if (! in_array($decision, ['approve', 'reject'], true)) {
            throw new ApiError('Unknown decision.', 'BAD_ACTION', 422);
        }
        $reason = trim((string) $reason);
        if ($decision === 'reject' && $reason === '') {
            $this->fail('reason', 'Give a reason for rejecting it.');
        }

        return DB::transaction(function () use ($by, $adj, $decision, $reason) {
            $adj = PurchaseAdjustment::lockForUpdate()->findOrFail($adj->id);
            $inv = SupplierInvoice::findOrFail($adj->supplier_invoice_id);
            if (! $by->canSeeSite($inv->site_id)) {
                throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            }
            if ($adj->approval_status !== 'pending') {
                throw new ApiError("That adjustment is already {$adj->approval_status}.", 'BAD_STATE', 409);
            }
            if ((int) $adj->created_by === $by->id && Setting::needsSecond($by)) {
                throw new ApiError('The person who entered an adjustment cannot approve it.', 'SELF_APPROVAL', 403);
            }
            $adj->update(['approval_status' => $decision === 'approve' ? 'approved' : 'rejected', 'approved_by' => $by->id, 'approved_at' => now(), 'decision_reason' => $reason ?: null]);
            if (! PurchaseAdjustment::where('supplier_invoice_id', $inv->id)->where('approval_status', 'pending')->exists() && $inv->exceptions) {
                // nothing is waiting any more: the "needs approval" warnings are settled and must not force a reason onto the invoice
                $left = array_values(array_filter((array) $inv->exceptions, fn ($e) => ! str_contains((string) $e, 'needs approval before the invoice')));
                $inv->update(['exceptions' => $left ?: null]);
            }
            Audit::record('purchase_adjustment.'.$decision, 'supplier_invoice', $inv->id, ['status' => 'pending'], ['adjustment' => $adj->id, 'amount_cents' => $adj->amount_cents], $reason ?: null, $inv->site_id);

            return $adj;
        });
    }

    /** True when an invoice still has an adjustment nobody has approved (or one that was rejected): it cannot be approved. */
    public function blocking(SupplierInvoice $inv): ?string
    {
        $pending = PurchaseAdjustment::where('supplier_invoice_id', $inv->id)->where('approval_status', 'pending')->count();
        if ($pending) {
            return "$pending adjustment(s) on this invoice are waiting for approval.";
        }
        if (PurchaseAdjustment::where('supplier_invoice_id', $inv->id)->where('approval_status', 'rejected')->exists()) {
            return 'An adjustment on this invoice was rejected. Delete the invoice and enter it again without it.';
        }

        return null;
    }

    /**
     * When the invoice is approved: spreads each approved "inventory" adjustment over the stock received on the order, by value of
     * what each goods receipt brought in. Done once per adjustment. A credit lowers the stock value, a charge raises it.
     */
    public function capitalise(User $by, SupplierInvoice $inv): void
    {
        $receipts = GoodsReceipt::where('purchase_order_id', $inv->purchase_order_id)->orderBy('id')->get();
        $adjs = PurchaseAdjustment::with('item')->where('supplier_invoice_id', $inv->id)->where('approval_status', 'approved')->whereNull('posted_at')->get()->filter(fn ($a) => $a->item->treatment === 'inventory');
        if ($adjs->isEmpty()) {
            return;
        }
        $w = $receipts->mapWithKeys(fn ($r) => [$r->id => (float) DB::table('goods_receipt_lines')->where('goods_receipt_id', $r->id)->get()->sum(fn ($l) => (float) $l->qty * $l->unit_cost_cents)]);
        foreach ($adjs as $a) {
            if ($receipts->isEmpty() || $w->sum() <= 0) {
                $a->update(['posted_at' => now(), 'remarks' => trim(($a->remarks ?? '').' Nothing received had a value to spread it over; booked to the invoice only.')]);

                continue;
            }
            $share = [];
            foreach ($w as $id => $x) {
                $share[$id] = (int) round($a->amount_cents * $x / $w->sum());
            }
            $share[$w->sortDesc()->keys()->first()] += $a->amount_cents - array_sum($share);   // the odd cents go to the biggest receipt
            foreach ($receipts as $rc) {
                if (($share[$rc->id] ?? 0) !== 0) {
                    app(LandedCostService::class)->add($by, $rc, mb_substr($a->item->name.' · '.$inv->invoice_no, 0, 80), $share[$rc->id] / 100, 'amount', $a->description, true);
                }
            }
            $a->update(['posted_at' => now()]);
            Audit::record('purchase_adjustment.post', 'supplier_invoice', $inv->id, null, ['adjustment' => $a->id, 'amount_cents' => $a->amount_cents], null, $inv->site_id);
        }
    }

    /** Records the price and any one-off discount of goods just received, so history shows both the original and the actual price. */
    public static function recordPrice(PurchaseOrder $po, int $receiptId, $line, float $qty): void
    {
        $standard = (int) ($line->standard_unit_cost_cents ?? $line->unit_cost_cents);
        $disc = $line->qty > 0 ? (int) round($line->discount_cents * $qty / $line->qty) : 0;
        DB::table('purchase_price_history')->insert(['stock_item_id' => $line->stock_item_id, 'supplier_id' => $po->supplier_id, 'purchase_order_id' => $po->id, 'goods_receipt_id' => $receiptId,
            'qty' => $qty, 'standard_cents' => $standard, 'actual_cents' => (int) $line->unit_cost_cents, 'discount_cents' => $disc, 'transaction_date' => now()->toDateString()]);
    }

    private function accountExists(string $key): bool
    {
        try {
            return (bool) ChartService::byKey($key);
        } catch (\Throwable) {
            return false;
        }
    }

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }
}
