<?php

namespace App\Services;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Setting;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Supplier invoices checked against the purchase order and what was actually received (a three-way match). Anything that does not match is
 * recorded as an exception on the invoice; approving such an invoice needs a reason, so a difference is always a decision someone made.
 * One invoice number per supplier, so the same paper cannot be entered twice. Paying invoices belongs to the finance phase.
 */
class InvoiceService
{
    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    /** What is still uninvoiced on each line of an order: received minus quantities on live (not void) invoices. @return array<int, float> line id => qty */
    public function uninvoiced(PurchaseOrder $po): array
    {
        $done = DB::table('supplier_invoice_lines')->join('supplier_invoices', 'supplier_invoices.id', '=', 'supplier_invoice_lines.supplier_invoice_id')
            ->where('supplier_invoices.purchase_order_id', $po->id)->where('supplier_invoices.status', '!=', 'void')->groupBy('purchase_order_line_id')
            ->selectRaw('purchase_order_line_id id, sum(qty) q')->pluck('q', 'id');
        $out = [];
        foreach ($po->lines as $l) {
            $out[$l->id] = max(0, round($l->received_qty - (float) ($done[$l->id] ?? 0), 3));
        }

        return $out;
    }

    /** @param list<array{purchase_order_line_id: mixed, qty: mixed, unit_cost: mixed}> $lines */
    public function enter(User $by, PurchaseOrder $po, string $no, string $date, mixed $statedTotal, array $lines, array $adjustments = [], ?string $supplierCuNo = null): SupplierInvoice
    {
        if (! $by->allows('purchasing.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if (! $by->canSeeSite($po->site_id)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        $no = trim($no);
        if ($no === '' || mb_strlen($no) > 60) {
            $this->fail('invoice_no', 'Enter the supplier\'s invoice number.');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            $this->fail('invoice_date', 'Use the invoice date like 2026-12-31.');
        }
        if (! is_numeric($statedTotal) || (float) $statedTotal < 0 || (float) $statedTotal > 1000000000) {
            $this->fail('stated_total', 'Enter the total printed on the invoice.');
        }
        if (SupplierInvoice::where('supplier_id', $po->supplier_id)->where('invoice_no', $no)->exists()) {
            $this->fail('invoice_no', 'This supplier\'s invoice number was already entered.');
        }
        $tol = (float) config('backoffice.invoice_price_tolerance_pct', 2.0);

        try {
            return DB::transaction(function () use ($by, $po, $no, $date, $statedTotal, $lines, $tol, $adjustments, $supplierCuNo) {
                $po = PurchaseOrder::with(['lines.item', 'supplier'])->lockForUpdate()->findOrFail($po->id);
                if (! in_array($po->status, ['partially_received', 'received', 'closed'], true)) {
                    throw new ApiError('Goods must have been received on the order before it can be invoiced.', 'BAD_STATE', 409);
                }
                $left = $this->uninvoiced($po);
                $byId = $po->lines->keyBy('id');
                $clean = [];
                $ex = [];
                $total = 0;
                foreach ($lines as $n => $l) {
                    if (($l['purchase_order_line_id'] ?? '') === '' || (($l['qty'] ?? '') === '' && ($l['unit_cost'] ?? '') === '')) {
                        continue;
                    }
                    $pl = $byId[(int) $l['purchase_order_line_id']] ?? $this->fail('lines', 'A line does not belong to this order.');
                    if (isset($clean[$pl->id])) {
                        $this->fail('lines', "{$pl->item->name} is on the invoice twice.");
                    }
                    if (! is_numeric($l['qty'] ?? null) || (float) $l['qty'] <= 0 || (float) $l['qty'] > 1000000) {
                        $this->fail('lines', "{$pl->item->name}: the quantity must be more than zero.");
                    }
                    if (! is_numeric($l['unit_cost'] ?? null) || (float) $l['unit_cost'] < 0 || (float) $l['unit_cost'] > 100000000) {
                        $this->fail('lines', "{$pl->item->name}: enter the unit price (zero or more).");
                    }
                    $q = round((float) $l['qty'], 3);
                    $gross = (int) round((float) $l['unit_cost'] * 100);               // the price printed on the invoice line
                    try {
                        $d = PurchaseAdjustmentService::lineDiscount($q, $gross, ($l['discount_type'] ?? '') ?: null, $l['discount_value'] ?? null);
                    } catch (\Illuminate\Validation\ValidationException) {
                        $this->fail('lines', "{$pl->item->name}: the discount must be a percentage up to 100 or an amount not more than the line.");
                    }
                    $c = $d['unit'];                                                    // what is actually payable per unit: this is what is matched and posted
                    $clean[$pl->id] = ['purchase_order_line_id' => $pl->id, 'qty' => $q, 'unit_cost_cents' => $c, 'gross_unit_cost_cents' => $gross, 'discount_cents' => $d['discount'],
                        'discount_type' => $d['discount'] > 0 ? $l['discount_type'] : null, 'discount_value' => $d['discount'] > 0 ? round((float) $l['discount_value'], 4) : null, 'net_cents' => $d['net']];
                    $total += $d['net'];
                    if ($q > $left[$pl->id] + 0.0005) {
                        $ex[] = "{$pl->item->name}: invoiced {$q} but only {$left[$pl->id]} received and not yet invoiced.";
                    }
                    // A discount agreed on the invoice is not a price difference: the printed price is compared with the order's price before discount.
                    $base = $d['discount'] > 0 ? (int) ($pl->standard_unit_cost_cents ?: $pl->unit_cost_cents) : (int) $pl->unit_cost_cents;
                    $cmp = $d['discount'] > 0 ? $gross : $c;
                    $pct = $base > 0 ? abs($cmp - $base) / $base * 100 : ($cmp > 0 ? 100 : 0);
                    if ($pct > $tol + 0.0001) {
                        $ex[] = "{$pl->item->name}: invoiced at ".number_format($cmp / 100, 2).' but ordered at '.number_format($base / 100, 2).'.';
                    }
                }
                if (! $clean) {
                    $this->fail('lines', 'Add at least one invoice line.');
                }
                // Adjustments (discounts, self-pickup allowance, rebates...) are separate records: they change what is payable, not the price of the items.
                $adj = app(PurchaseAdjustmentService::class)->clean($by, ['supplier_id' => $po->supplier_id, 'invoice_no' => $no], $adjustments, $total);
                $adjTotal = array_sum(array_column($adj, 'amount_cents'));
                $stated = (int) round((float) $statedTotal * 100);
                if (abs($stated - ($total + $adjTotal)) > 1) {
                    $ex[] = 'The invoice total '.number_format($stated / 100, 2).' differs from its lines'.($adj ? ' and adjustments' : '').' ('.number_format(($total + $adjTotal) / 100, 2).').';
                }
                foreach ($adj as $a) {
                    $a['approval_status'] === 'pending' && $ex[] = 'Adjustment '.number_format($a['amount_cents'] / 100, 2).' ('.$a['description'].') needs approval before the invoice can be approved.';
                }
                $inv = SupplierInvoice::create(['supplier_id' => $po->supplier_id, 'purchase_order_id' => $po->id, 'site_id' => $po->site_id, 'invoice_no' => $no, 'invoice_date' => $date,
                    'due_date' => SupplierTerms::dueDate($po->supplier, $date), 'stated_total_cents' => $stated, 'lines_total_cents' => $total, 'adjustments_total_cents' => $adjTotal,
                    'status' => 'entered', 'exceptions' => $ex ?: null, 'entered_by' => $by->id, 'supplier_cu_no' => ($c = trim((string) $supplierCuNo)) !== '' ? mb_substr($c, 0, 60) : null]);
                foreach ($clean as $c) {
                    $inv->lines()->create($c);
                }
                foreach ($adj as $a) {
                    \App\Models\PurchaseAdjustment::create($a + ['supplier_invoice_id' => $inv->id]);
                }
                app(TaxService::class)->stampInvoice($inv);
                Audit::record('invoice.enter', 'supplier_invoice', $inv->id, null, ['invoice_no' => $no, 'po' => $po->number, 'total_cents' => $total, 'exceptions' => count($ex)], null, $po->site_id);

                return $inv;
            });
        } catch (UniqueConstraintViolationException) {
            $this->fail('invoice_no', 'This supplier\'s invoice number was already entered.');
        }
    }

    /** approve (entered or disputed → approved; a reason is needed when there are exceptions) | dispute (entered, reason) | void (entered or disputed, reason) */
    /** Correct the header of an invoice that is not yet approved (number and date; the due date follows the supplier's terms). To change the lines, delete it and enter it again. */
    public function amend(User $by, SupplierInvoice $inv, string $no, string $date): SupplierInvoice
    {
        if (! $by->allows('purchasing.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }

        return DB::transaction(function () use ($by, $inv, $no, $date) {
            $inv = SupplierInvoice::with('supplier')->lockForUpdate()->findOrFail($inv->id);
            if (! $by->canSeeSite($inv->site_id)) {
                throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            }
            if (! in_array($inv->status, ['entered', 'disputed'], true)) {
                throw new ApiError("A {$inv->status} invoice can no longer be edited.", 'BAD_STATE', 409);
            }
            $no = trim($no);
            if ($no === '' || mb_strlen($no) > 60) {
                $this->fail('invoice_no', 'Enter the supplier\'s invoice number.');
            }
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                $this->fail('invoice_date', 'Use the invoice date like 2026-12-31.');
            }
            if (SupplierInvoice::where('supplier_id', $inv->supplier_id)->where('invoice_no', $no)->where('id', '!=', $inv->id)->exists()) {
                $this->fail('invoice_no', 'This supplier\'s invoice number was already entered.');
            }
            $before = ['invoice_no' => $inv->invoice_no, 'invoice_date' => (string) $inv->invoice_date?->toDateString(), 'due_date' => (string) $inv->due_date?->toDateString()];
            $inv->update(['invoice_no' => $no, 'invoice_date' => $date, 'due_date' => SupplierTerms::dueDate($inv->supplier, $date)]);
            Audit::record('invoice.edit', 'supplier_invoice', $inv->id, $before, ['invoice_no' => $no, 'invoice_date' => $date], null, $inv->site_id, $by->id);

            return $inv;
        });
    }

    public function act(User $by, SupplierInvoice $inv, string $action, ?string $reason = null): SupplierInvoice
    {
        $map = ['approve' => [['entered', 'disputed'], 'approved', 'purchasing.approve'], 'dispute' => [['entered'], 'disputed', 'purchasing.manage'], 'void' => [['entered', 'disputed'], 'void', 'purchasing.manage']];
        [$from, $to, $perm] = $map[$action] ?? throw new ApiError('Unknown action.', 'BAD_ACTION', 422);
        if (! $by->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $reason = trim((string) $reason);

        return DB::transaction(function () use ($by, $inv, $action, $from, $to, $reason) {
            $inv = SupplierInvoice::lockForUpdate()->findOrFail($inv->id);
            if (! $by->canSeeSite($inv->site_id)) {
                throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            }
            if (! in_array($inv->status, $from, true)) {
                throw new ApiError("A {$inv->status} invoice cannot be {$action}d.", 'BAD_STATE', 409);
            }
            if (($action !== 'approve' || ! empty($inv->exceptions) || $inv->status === 'disputed') && $reason === '') {
                $this->fail('reason', $action === 'approve' ? 'Give the reason for approving despite the differences.' : 'Give a reason.');
            }
            if ($action === 'approve' && ($why = app(PurchaseAdjustmentService::class)->blocking($inv))) {
                throw new ApiError($why, 'ADJUSTMENT_PENDING', 409);
            }
            if ($action === 'approve') {
                app(AuthorityService::class)->check($by, 'invoice.approve', (int) $inv->stated_total_cents);
            }
            if ($action === 'approve' && Setting::needsSecond($by) && (int) $inv->entered_by === $by->id) {
                throw new ApiError('The person who entered the invoice cannot approve it.', 'SELF_APPROVAL', 403);
            }
            $upd = ['status' => $to, 'status_reason' => $reason ?: null];
            if ($action === 'approve') {
                $upd += ['approved_by' => $by->id, 'approved_at' => now()];
            }
            $before = ['status' => $inv->status];
            $inv->update($upd);
            $action === 'approve' && app(PurchaseAdjustmentService::class)->capitalise($by, $inv);
            $action === 'approve' && app(EtimsService::class)->autoReport($by, $inv);   // an approved purchase goes to eTIMS by itself when eTIMS is on
            Audit::record("invoice.$action", 'supplier_invoice', $inv->id, $before, ['status' => $to, 'exceptions' => count($inv->exceptions ?? [])], $reason ?: null, $inv->site_id);

            return $inv;
        });
    }

    /** Approved invoices still to pay, soonest due first, with how late each is. @return list<array<string, mixed>> */
    public function payables(User $u, ?int $siteId = null): array
    {
        $ids = $u->siteIds();
        $today = now()->startOfDay();

        return SupplierInvoice::with('supplier')->where('status', 'approved')->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->when($siteId && $u->canSeeSite($siteId), fn ($q) => $q->where('site_id', $siteId))
            ->orderBy('due_date')->limit(500)->get()->map(fn ($i) => ['id' => $i->id, 'supplier' => $i->supplier->name, 'invoice_no' => $i->invoice_no, 'due' => $i->due_date->toDateString(), 'amount_cents' => (int) $i->stated_total_cents,
                'days_late' => max(0, (int) $i->due_date->startOfDay()->diffInDays($today, false))])->all();
    }
}
