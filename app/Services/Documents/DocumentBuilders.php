<?php

namespace App\Services\Documents;

use App\Models\{ArCreditNote, ArInvoice, CorporateAccount, Customer, Employee, Event, EventInvoice, EventQuote, Expense, FinancialAccount, GoodsReceipt, JournalEntry, PaymentBatch, Payslip, PayrollRun, PettyVoucher,
    ProductionOrder, PurchaseOrder, Requisition, Shift, Site, StockCount, StockItem, StockTransfer, StorageRequisition, StorageTransfer, Storage, Supplier, SupplierInvoice, SupplierReturn, TicketOrder, User, WriteOff};
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Turns one real record into the plain structure the renderer prints:
 * number, status, date, site, parties (key => lines of text), meta (key => value), tables (key => rows), totals (key => text).
 * The keys are the ones DocumentRegistry declares, so a template can show, hide or rename each part.
 */
final class DocumentBuilders
{
    public static function money(int|float|null $cents): string
    {
        return number_format(((int) $cents) / 100, 2);
    }

    public static function qty(float|int|string|null $q): string
    {
        $s = rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.');

        return $s === '' ? '0' : $s;
    }

    public static function date(mixed $v, string $fmt = 'j M Y'): string
    {
        try {
            return $v ? Carbon::parse($v)->format($fmt) : '';
        } catch (\Throwable) {
            return (string) $v;
        }
    }

    private static function status(?string $s): string
    {
        return ucfirst(str_replace('_', ' ', (string) $s));
    }

    /** @return array<int, StockItem> */
    private static function items(iterable $ids): array
    {
        return StockItem::whereIn('id', collect($ids)->unique()->all())->get()->keyBy('id')->all();
    }

    private static function itemCols(?StockItem $i): array
    {
        return ['code' => $i->code ?? '', 'item' => $i->name ?? 'Item', 'unit' => $i->unit ?? ''];
    }

    private static function person(?int $id): string
    {
        return $id ? (string) User::whereKey($id)->value('name') : '';
    }

    private static function supplier(?int $id): array
    {
        $s = $id ? Supplier::find($id) : null;

        return $s ? array_values(array_filter([$s->name, $s->contact, $s->phone, $s->email, $s->tax_pin ? 'PIN '.$s->tax_pin : null])) : [];
    }

    private static function siteLines(?Site $s): array
    {
        return $s ? [$s->name] : [];
    }

    private static function base(string $number, ?string $status, mixed $date, ?Site $site, array $extra = []): array
    {
        return $extra + ['number' => $number, 'status' => $status, 'date' => self::date($date), 'site' => $site, 'site_id' => $site?->id, 'currency' => $site?->currency ?: 'KES',
            'parties' => [], 'meta' => [], 'tables' => [], 'totals' => [], 'notes' => null, 'void' => in_array($status, ['void', 'voided', 'cancelled', 'rejected'], true), 'total_cents' => null];
    }

    /** @return array<string, mixed> */
    public static function build(string $type, int $id, ?Request $r = null): array
    {
        return match ($type) {
            'lpo' => self::lpo($id), 'grn' => self::grn($id), 'supplier_invoice' => self::supplierInvoice($id), 'supplier_return' => self::supplierReturn($id), 'payment_batch' => self::paymentBatch($id),
            'requisition' => self::requisition($id), 'storage_requisition' => self::storageRequisition($id), 'stock_transfer' => self::stockTransfer($id), 'storage_transfer' => self::storageTransfer($id),
            'stock_count' => self::stockCount($id), 'write_off' => self::writeOff($id), 'production_order' => self::production($id),
            'ar_invoice' => self::arInvoice($id), 'ar_credit_note' => self::arCreditNote($id), 'sales_record' => self::salesRecord($id), 'sales_receipt' => self::salesReceipt($id), 'petty_voucher' => self::petty($id), 'expense_voucher' => self::expense($id), 'journal_voucher' => self::journal($id),
            'payslip' => self::payslip($id), 'rota' => self::rota($id, $r), 'event_quote' => self::eventQuote($id), 'event_invoice' => self::eventInvoice($id), 'ticket_order' => self::ticketOrder($id), 'till_shift' => self::tillShift($id),
        };
    }

    /** The newest record of a type, for previewing a template with real data; null when there is none yet. */
    public static function latestId(string $type): ?int
    {
        $model = ['lpo' => PurchaseOrder::class, 'grn' => GoodsReceipt::class, 'supplier_invoice' => SupplierInvoice::class, 'supplier_return' => SupplierReturn::class, 'payment_batch' => PaymentBatch::class, 'requisition' => Requisition::class,
            'storage_requisition' => StorageRequisition::class, 'stock_transfer' => StockTransfer::class, 'storage_transfer' => StorageTransfer::class, 'stock_count' => StockCount::class, 'write_off' => WriteOff::class,
            'production_order' => ProductionOrder::class, 'ar_invoice' => ArInvoice::class, 'ar_credit_note' => ArCreditNote::class, 'sales_record' => \App\Models\SalesRecord::class, 'sales_receipt' => \App\Models\SalesReceipt::class, 'petty_voucher' => PettyVoucher::class, 'expense_voucher' => Expense::class,
            'journal_voucher' => JournalEntry::class, 'payslip' => Payslip::class, 'rota' => Site::class, 'event_quote' => EventQuote::class, 'event_invoice' => EventInvoice::class, 'ticket_order' => TicketOrder::class, 'till_shift' => Shift::class][$type] ?? null;

        return $model ? ($model::query()->orderByDesc('id')->value('id') ?: null) : null;
    }

    // ---- purchasing ----

    private static function lpo(int $id): array
    {
        $o = PurchaseOrder::findOrFail($id);
        $site = Site::find($o->site_id);
        $lines = DB::table('purchase_order_lines')->where('purchase_order_id', $o->id)->orderBy('id')->get();
        $items = self::items($lines->pluck('stock_item_id'));
        $sup = Supplier::find($o->supplier_id);
        $sum = 0;
        $rows = [];
        foreach ($lines as $l) {
            $amt = (int) round($l->qty * $l->unit_cost_cents);
            $sum += $amt;
            $rows[] = self::itemCols($items[$l->stock_item_id] ?? null) + ['qty' => self::qty($l->qty), 'unit_cost' => self::money($l->unit_cost_cents), 'amount' => self::money($amt)];
        }
        $d = self::base($o->number, $o->status, $o->created_at, $site, ['total_cents' => $sum]);
        $d['parties'] = ['supplier' => self::supplier($o->supplier_id), 'deliver_to' => self::siteLines($site)];
        $d['meta'] = ['expected' => self::date($o->expected_date), 'terms' => $sup && $sup->payment_terms_days ? $sup->payment_terms_days.' days' : '', 'status' => self::status($o->status)];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['totals'] = ['subtotal' => self::money($sum), 'total' => self::money($sum)];
        $d['notes'] = $o->notes;

        return $d;
    }

    private static function grn(int $id): array
    {
        $g = GoodsReceipt::findOrFail($id);
        $po = PurchaseOrder::find($g->purchase_order_id);
        $site = Site::find($g->site_id);
        $lines = DB::table('goods_receipt_lines')->where('goods_receipt_id', $g->id)->orderBy('id')->get();
        $items = self::items($lines->pluck('stock_item_id'));
        $sum = 0;
        $rows = [];
        foreach ($lines as $l) {
            $amt = (int) round($l->qty * $l->unit_cost_cents);
            $sum += $amt;
            $rows[] = self::itemCols($items[$l->stock_item_id] ?? null) + ['qty' => self::qty($l->qty), 'unit_cost' => self::money($l->unit_cost_cents), 'amount' => self::money($amt), 'batch' => (string) ($l->batch_no ?? ''), 'expiry' => self::date($l->expiry_date)];
        }
        $d = self::base('GRN-'.str_pad((string) $g->id, 5, '0', STR_PAD_LEFT), null, $g->created_at, $site, ['total_cents' => $sum]);
        $d['parties'] = ['supplier' => self::supplier($po?->supplier_id), 'receiving_site' => self::siteLines($site)];
        $d['meta'] = ['po' => $po?->number ?? '', 'reference' => (string) $g->reference, 'received_by' => self::person($g->received_by)];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['totals'] = ['total' => self::money($sum)];
        $d['notes'] = $g->notes;

        return $d;
    }

    private static function supplierInvoice(int $id): array
    {
        $i = SupplierInvoice::findOrFail($id);
        $site = Site::find($i->site_id);
        $po = $i->purchase_order_id ? PurchaseOrder::find($i->purchase_order_id) : null;
        $lines = DB::table('supplier_invoice_lines')->where('supplier_invoice_id', $i->id)->orderBy('id')->get();
        $poLines = DB::table('purchase_order_lines')->whereIn('id', $lines->pluck('purchase_order_line_id')->filter())->get()->keyBy('id');
        $items = self::items($poLines->pluck('stock_item_id'));
        $rows = [];
        foreach ($lines as $l) {
            $pl = $poLines[$l->purchase_order_line_id] ?? null;
            $off = (int) ($l->discount_cents ?? 0) > 0 ? ' (less '.(($l->discount_type ?? '') === 'percent' ? rtrim(rtrim(number_format((float) $l->discount_value, 2), '0'), '.').'%' : self::money($l->discount_cents)).')' : '';
            $rows[] = ['item' => ($pl ? ($items[$pl->stock_item_id]->name ?? 'Item') : 'Item').$off, 'qty' => self::qty($l->qty), 'unit_cost' => self::money($l->gross_unit_cost_cents ?? $l->unit_cost_cents), 'amount' => self::money((int) ($l->net_cents ?? round($l->qty * $l->unit_cost_cents)))];
        }
        $d = self::base('INV '.$i->invoice_no, $i->status, $i->invoice_date, $site, ['total_cents' => (int) $i->stated_total_cents]);
        $d['parties'] = ['supplier' => self::supplier($i->supplier_id)];
        $d['meta'] = ['invoice_date' => self::date($i->invoice_date), 'due_date' => self::date($i->due_date), 'po' => $po?->number ?? '', 'status' => self::status($i->status)];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['totals'] = ['net' => self::money($i->taxable_cents ?: $i->lines_total_cents), 'tax' => self::money($i->tax_cents), 'wht' => (int) $i->wht_cents ? '-'.self::money($i->wht_cents) : '', 'total' => self::money($i->stated_total_cents)];

        return $d;
    }

    private static function supplierReturn(int $id): array
    {
        $r = SupplierReturn::findOrFail($id);
        $site = Site::find($r->site_id);
        $lines = DB::table('supplier_return_lines')->where('supplier_return_id', $r->id)->orderBy('id')->get();
        $items = self::items($lines->pluck('stock_item_id'));
        $rows = [];
        foreach ($lines as $l) {
            $rows[] = self::itemCols($items[$l->stock_item_id] ?? null) + ['qty' => self::qty($l->qty), 'unit_cost' => self::money($l->credit_unit_cents), 'amount' => self::money((int) round($l->qty * $l->credit_unit_cents))];
        }
        $d = self::base($r->number, $r->status, $r->created_at, $site, ['total_cents' => (int) $r->credit_cents]);
        $d['parties'] = ['supplier' => self::supplier($r->supplier_id), 'site' => self::siteLines($site)];
        $d['meta'] = ['reason' => (string) $r->reason, 'credit_note' => (string) $r->credit_note_no, 'po' => $r->purchase_order_id ? (string) PurchaseOrder::whereKey($r->purchase_order_id)->value('number') : ''];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['totals'] = ['total' => self::money($r->credit_cents)];

        return $d;
    }

    private static function paymentBatch(int $id): array
    {
        $b = PaymentBatch::findOrFail($id);
        $acc = FinancialAccount::find($b->financial_account_id);
        $site = $acc?->site_id ? Site::find($acc->site_id) : null;
        $rows = [];
        foreach (DB::table('payment_batch_lines')->where('payment_batch_id', $b->id)->orderBy('id')->get() as $l) {
            $inv = SupplierInvoice::find($l->supplier_invoice_id);
            $rows[] = ['supplier' => (string) ($inv ? Supplier::whereKey($inv->supplier_id)->value('name') : ''), 'invoice' => $inv->invoice_no ?? '', 'invoice_date' => self::date($inv->invoice_date ?? null), 'amount' => self::money($l->amount_cents)];
        }
        $d = self::base($b->number, $b->status, $b->paid_at ?: $b->created_at, $site, ['total_cents' => (int) $b->total_cents]);
        $d['currency'] = $acc->currency ?? $d['currency'];
        $d['parties'] = ['paid_from' => array_values(array_filter([$acc?->name]))];
        $d['meta'] = ['reference' => (string) $b->payment_reference, 'status' => self::status($b->status), 'paid_on' => self::date($b->paid_at)];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['totals'] = ['total' => self::money($b->total_cents)];

        return $d;
    }

    // ---- inventory ----

    private static function requisition(int $id): array
    {
        $q = Requisition::findOrFail($id);
        $from = Site::find($q->requesting_site_id);
        $to = Site::find($q->supplying_site_id);
        $lines = DB::table('requisition_lines')->where('requisition_id', $q->id)->orderBy('id')->get();
        $items = self::items($lines->pluck('stock_item_id'));
        $rows = $lines->map(fn ($l) => self::itemCols($items[$l->stock_item_id] ?? null) + ['requested' => self::qty($l->qty_requested), 'approved' => $l->qty_approved === null ? '' : self::qty($l->qty_approved)])->all();
        $d = self::base($q->number, $q->status, $q->created_at, $from);
        $d['parties'] = ['requesting' => self::siteLines($from), 'supplying' => self::siteLines($to)];
        $d['meta'] = ['needed_by' => self::date($q->needed_by), 'status' => self::status($q->status)];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['notes'] = $q->notes;

        return $d;
    }

    private static function storageRequisition(int $id): array
    {
        $q = StorageRequisition::findOrFail($id);
        $site = Site::find($q->site_id);
        $lines = DB::table('storage_requisition_lines')->where('storage_requisition_id', $q->id)->orderBy('id')->get();
        $items = self::items($lines->pluck('stock_item_id'));
        $rows = $lines->map(fn ($l) => self::itemCols($items[$l->stock_item_id] ?? null) + ['requested' => self::qty($l->qty_requested), 'approved' => $l->qty_approved === null ? '' : self::qty($l->qty_approved)])->all();
        $d = self::base($q->number, $q->status, $q->created_at, $site);
        $d['parties'] = ['site' => self::siteLines($site), 'from' => [(string) Storage::whereKey($q->from_storage_id)->value('name')], 'to' => [(string) Storage::whereKey($q->to_storage_id)->value('name')]];
        $d['meta'] = ['status' => self::status($q->status), 'note' => (string) $q->note];
        $d['tables']['lines'] = ['rows' => $rows];

        return $d;
    }

    private static function stockTransfer(int $id): array
    {
        $t = StockTransfer::findOrFail($id);
        $from = Site::find($t->from_site_id);
        $to = Site::find($t->to_site_id);
        $lines = DB::table('stock_transfer_lines')->where('stock_transfer_id', $t->id)->orderBy('id')->get();
        $items = self::items($lines->pluck('stock_item_id'));
        $rows = $lines->map(fn ($l) => self::itemCols($items[$l->stock_item_id] ?? null) + ['sent' => self::qty($l->qty), 'received' => $l->received_qty === null ? '' : self::qty($l->received_qty)])->all();
        $d = self::base($t->number, $t->status, $t->created_at, $from);
        $d['parties'] = ['from' => self::siteLines($from), 'to' => self::siteLines($to)];
        $d['meta'] = ['status' => self::status($t->status), 'note' => (string) $t->notes];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['site_ids'] = [$t->from_site_id, $t->to_site_id];

        return $d;
    }

    private static function storageTransfer(int $id): array
    {
        $t = StorageTransfer::findOrFail($id);
        $site = Site::find($t->site_id);
        $lines = DB::table('storage_transfer_lines')->where('storage_transfer_id', $t->id)->orderBy('id')->get();
        $items = self::items($lines->pluck('stock_item_id'));
        $sum = 0;
        $rows = [];
        foreach ($lines as $l) {
            $amt = (int) round($l->qty * $l->cost_unit_cents);
            $sum += $amt;
            $rows[] = self::itemCols($items[$l->stock_item_id] ?? null) + ['qty' => self::qty($l->qty), 'unit_cost' => self::money($l->cost_unit_cents), 'amount' => self::money($amt)];
        }
        $d = self::base($t->number, $t->status, $t->created_at, $site, ['total_cents' => $sum]);
        $d['parties'] = ['site' => self::siteLines($site), 'from' => [(string) Storage::whereKey($t->from_storage_id)->value('name')], 'to' => [(string) Storage::whereKey($t->to_storage_id)->value('name')]];
        $d['meta'] = ['status' => self::status($t->status), 'note' => (string) $t->note];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['totals'] = ['total' => self::money($sum)];

        return $d;
    }

    private static function stockCount(int $id): array
    {
        $c = StockCount::findOrFail($id);
        $site = Site::find($c->site_id);
        $lines = DB::table('stock_count_lines')->where('stock_count_id', $c->id)->orderBy('id')->get();
        $items = self::items($lines->pluck('stock_item_id'));
        $rows = $lines->map(fn ($l) => self::itemCols($items[$l->stock_item_id] ?? null) + ['expected' => self::qty($l->expected_qty), 'counted' => $l->counted_qty === null ? '' : self::qty($l->counted_qty),
            'variance' => $l->counted_qty === null ? '' : self::qty($l->counted_qty - $l->expected_qty)])->sortBy('item')->values()->all();
        $d = self::base($c->number, $c->status, $c->created_at, $site);
        $d['parties'] = ['site' => self::siteLines($site)];
        $d['meta'] = ['storage' => $c->storage_id ? (string) Storage::whereKey($c->storage_id)->value('name') : '', 'take_date' => self::date($c->take_date), 'status' => self::status($c->status), 'note' => (string) $c->notes];
        $d['tables']['lines'] = ['rows' => $rows];

        return $d;
    }

    private static function writeOff(int $id): array
    {
        $w = WriteOff::findOrFail($id);
        $site = Site::find($w->site_id);
        $lines = DB::table('write_off_lines')->where('write_off_id', $w->id)->orderBy('id')->get();
        $items = self::items($lines->pluck('stock_item_id'));
        $rows = $lines->map(fn ($l) => self::itemCols($items[$l->stock_item_id] ?? null) + ['qty' => self::qty($l->qty), 'unit_cost' => self::money($l->cost_unit_cents), 'amount' => self::money((int) round($l->qty * $l->cost_unit_cents))])->all();
        $d = self::base($w->number, $w->status, $w->created_at, $site, ['total_cents' => (int) $w->value_cents]);
        $d['parties'] = ['site' => self::siteLines($site)];
        $d['meta'] = ['storage' => $w->storage_id ? (string) Storage::whereKey($w->storage_id)->value('name') : '', 'reason' => self::status($w->reason_code).($w->note ? ' - '.$w->note : ''), 'status' => self::status($w->status)];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['totals'] = ['total' => self::money($w->value_cents)];

        return $d;
    }

    private static function production(int $id): array
    {
        $p = ProductionOrder::findOrFail($id);
        $site = Site::find($p->site_id);
        $lines = DB::table('production_lines')->where('production_order_id', $p->id)->orderBy('id')->get();
        $items = self::items($lines->pluck('stock_item_id'));
        $mk = fn ($dir) => $lines->where('direction', $dir)->map(fn ($l) => self::itemCols($items[$l->stock_item_id] ?? null) + ['qty' => self::qty($l->qty), 'unit_cost' => self::money($l->unit_cost_cents), 'amount' => self::money((int) round($l->qty * $l->unit_cost_cents))])->values()->all();
        $d = self::base('PRD-'.str_pad((string) $p->id, 5, '0', STR_PAD_LEFT), $p->status, $p->created_at, $site);
        $d['parties'] = ['site' => self::siteLines($site)];
        $d['meta'] = ['storage' => $p->storage_id ? (string) Storage::whereKey($p->storage_id)->value('name') : '', 'kind' => self::status($p->kind), 'status' => self::status($p->status), 'note' => (string) $p->note];
        $d['tables'] = ['inputs' => ['rows' => $mk('in') ?: $mk('input')], 'outputs' => ['rows' => $mk('out') ?: $mk('output')]];

        return $d;
    }

    // ---- finance ----

    private static function arParty(?int $accountId): array
    {
        $a = $accountId ? CorporateAccount::find($accountId) : null;
        $c = $a ? Customer::find($a->customer_id) : null;

        return [$a, array_values(array_filter([$c->display_name ?? $a?->number, $c?->legal_name && $c->legal_name !== $c->display_name ? $c->legal_name : null]))];
    }

    private static function arInvoice(int $id): array
    {
        $i = ArInvoice::findOrFail($id);
        $site = $i->site_id ? Site::find($i->site_id) : null;
        [$a, $party] = self::arParty($i->corporate_account_id);
        $rows = DB::table('ar_invoice_lines')->where('ar_invoice_id', $i->id)->orderBy('id')->get()->map(fn ($l) => ['description' => $l->description, 'qty' => self::qty($l->qty), 'unit_price' => self::money($l->unit_cents),
            'tax' => rtrim(rtrim(number_format($l->tax_pct, 3), '0'), '.').'%', 'amount' => self::money($l->net_cents)])->all();
        $d = self::base($i->number, $i->status, $i->issue_date, $site, ['total_cents' => (int) $i->total_cents]);
        $d['parties'] = ['customer' => $party];
        $d['meta'] = ['account' => $a->number ?? '', 'reference' => (string) $i->reference, 'issue_date' => self::date($i->issue_date), 'due_date' => self::date($i->due_date)];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['totals'] = ['subtotal' => self::money($i->subtotal_cents), 'tax' => self::money($i->tax_cents), 'total' => self::money($i->total_cents)];
        $d['notes'] = $i->notes;

        return $d;
    }

    private static function salesRecord(int $id): array
    {
        $r = \App\Models\SalesRecord::findOrFail($id);
        $site = Site::find($r->site_id);
        $d = self::base($r->number, $r->status, $r->record_date, $site, ['total_cents' => (int) $r->total_cents]);
        $d['parties'] = ['customer' => array_values(array_filter([$r->customer_name, $r->customer_pin ? 'PIN '.$r->customer_pin : null]))];
        $d['meta'] = ['site' => $site->name ?? '', 'sale_date' => self::date($r->record_date), 'due_date' => $r->due_date ? self::date($r->due_date) : '', 'etims' => (string) app(\App\Services\EtimsSales::class)->cuNumber('sales_record', $r->id)];
        $d['tables']['lines'] = ['rows' => collect($r->lines)->map(fn ($l) => ['description' => $l['description'], 'qty' => self::qty($l['qty']), 'unit_price' => self::money($l['unit_cents']), 'tax' => rtrim(rtrim(number_format((float) $l['tax_pct'], 2), '0'), '.').'%', 'amount' => self::money($l['net_cents'])])->all()];
        $d['totals'] = ['subtotal' => self::money($r->subtotal_cents), 'tax' => self::money($r->tax_cents), 'total' => self::money($r->total_cents), 'paid' => self::money($r->paid_cents), 'balance' => self::money($r->balance())];

        return $d;
    }

    private static function salesReceipt(int $id): array
    {
        $c = \App\Models\SalesReceipt::findOrFail($id);
        $r = \App\Models\SalesRecord::findOrFail($c->sales_record_id);
        $site = Site::find($c->site_id);
        $after = max(0, (int) $r->total_cents - (int) DB::table('sales_receipts')->where('sales_record_id', $r->id)->where('id', '<=', $c->id)->sum('amount_cents'));
        $d = self::base($c->number, null, $c->received_on, $site, ['total_cents' => (int) $c->amount_cents]);
        $d['parties'] = ['customer' => array_values(array_filter([$r->customer_name, $r->customer_pin ? 'PIN '.$r->customer_pin : null]))];
        $d['meta'] = ['sale' => $r->number, 'method' => \App\Services\SalesRecordService::METHODS[$c->method] ?? $c->method, 'reference' => (string) $c->reference,
            'kind' => $c->kind === 'deposit' ? 'a deposit (the sale is reported to eTIMS once it is fully paid)' : 'a payment', 'etims' => (string) app(\App\Services\EtimsSales::class)->cuNumber('sales_record', $r->id)];
        $d['totals'] = ['amount' => self::money($c->amount_cents), 'balance' => self::money($after)];

        return $d;
    }

    private static function arCreditNote(int $id): array
    {
        $n = ArCreditNote::findOrFail($id);
        [$a, $party] = self::arParty($n->corporate_account_id);
        $rows = collect($n->lines ?? [])->map(fn ($l) => ['description' => $l['description'] ?? '', 'qty' => self::qty($l['qty'] ?? 1), 'unit_price' => self::money($l['unit_cents'] ?? 0), 'amount' => self::money($l['net_cents'] ?? 0)])->all();
        $d = self::base($n->number, null, $n->issue_date, null, ['total_cents' => (int) $n->total_cents]);
        $d['parties'] = ['customer' => $party];
        $d['meta'] = ['account' => $a->number ?? '', 'invoice' => (string) ArInvoice::whereKey($n->ar_invoice_id)->value('number'), 'issue_date' => self::date($n->issue_date), 'reason' => (string) $n->reason];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['totals'] = ['subtotal' => self::money($n->subtotal_cents), 'tax' => self::money($n->tax_cents), 'total' => self::money($n->total_cents)];

        return $d;
    }

    private static function petty(int $id): array
    {
        $v = PettyVoucher::findOrFail($id);
        $site = $v->site_id ? Site::find($v->site_id) : null;
        $d = self::base($v->number, $v->status, $v->voucher_date, $site, ['total_cents' => (int) $v->amount_cents]);
        $d['currency'] = $v->currency ?: $d['currency'];
        $d['parties'] = ['payee' => [(string) $v->payee]];
        $d['meta'] = ['account' => (string) FinancialAccount::whereKey($v->financial_account_id)->value('name'), 'category' => (string) DB::table('expense_categories')->where('id', $v->expense_category_id)->value('name'), 'receipt' => (string) $v->receipt_ref, 'status' => self::status($v->status)];
        $d['tables']['lines'] = ['rows' => [['description' => (string) $v->description, 'amount' => self::money($v->amount_cents)]]];
        $d['totals'] = ['tax' => (int) $v->tax_cents ? self::money($v->tax_cents) : '', 'total' => self::money($v->amount_cents)];

        return $d;
    }

    private static function expense(int $id): array
    {
        $e = Expense::findOrFail($id);
        $site = $e->site_id ? Site::find($e->site_id) : null;
        $who = Employee::find($e->claimant_id);
        $d = self::base($e->number, $e->status, $e->expense_date, $site, ['total_cents' => (int) $e->amount_cents]);
        $d['currency'] = $e->currency ?: $d['currency'];
        $d['parties'] = ['claimant' => [$who->display_name ?? self::person($e->claimant_id)]];
        $d['meta'] = ['category' => (string) DB::table('expense_categories')->where('id', $e->expense_category_id)->value('name'), 'receipt' => (string) $e->receipt_ref, 'status' => self::status($e->status), 'paid_on' => self::date($e->paid_at)];
        $d['tables']['lines'] = ['rows' => [['description' => (string) $e->description, 'amount' => self::money($e->amount_cents)]]];
        $d['totals'] = ['tax' => (int) $e->tax_cents ? self::money($e->tax_cents) : '', 'total' => self::money($e->amount_cents)];

        return $d;
    }

    private static function journal(int $id): array
    {
        $j = JournalEntry::findOrFail($id);
        $site = $j->site_id ? Site::find($j->site_id) : null;
        $lines = DB::table('journal_lines')->where('journal_entry_id', $j->id)->orderBy('id')->get();
        $acc = DB::table('gl_accounts')->whereIn('id', $lines->pluck('gl_account_id'))->get()->keyBy('id');
        $rows = $lines->map(fn ($l) => ['account' => ($acc[$l->gl_account_id]->code ?? '').' '.($acc[$l->gl_account_id]->name ?? ''), 'memo' => (string) $l->memo,
            'debit' => $l->debit_cents ? self::money($l->debit_cents) : '', 'credit' => $l->credit_cents ? self::money($l->credit_cents) : ''])->all();
        $d = self::base($j->number, $j->status, $j->entry_date, $site);
        $d['meta'] = ['site' => $site->name ?? 'All', 'description' => (string) $j->description, 'status' => self::status($j->status), 'source' => (string) $j->source_type];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['totals'] = ['debit' => self::money($lines->sum('debit_cents')), 'credit' => self::money($lines->sum('credit_cents'))];
        $d['notes'] = $j->reason;

        return $d;
    }

    // ---- people ----

    private static function payslip(int $id): array
    {
        $s = Payslip::findOrFail($id);
        $run = PayrollRun::find($s->payroll_run_id);
        $snap = (array) $s->snapshot;
        $e = (array) ($snap['employee'] ?? []);
        $per = (array) ($snap['period'] ?? []);
        $lines = collect($s->lines);
        $m = fn ($sec) => $lines->whereIn('section', $sec)->map(fn ($l) => ['label' => $l['label'], 'amount' => self::money($l['amount_cents'])])->values()->all();
        $d = self::base($s->number, $run->status ?? null, $per['end'] ?? null, null);
        $d['currency'] = $per['currency'] ?? ($run->currency ?? 'KES');
        $d['parties'] = ['employee' => array_values(array_filter([($e['name'] ?? '').' ('.($e['number'] ?? '').')', ! empty($e['kra_pin']) ? 'KRA PIN '.$e['kra_pin'] : null, ! empty($e['nssf_number']) ? 'NSSF '.$e['nssf_number'] : null, ! empty($e['shif_number']) ? 'SHIF '.$e['shif_number'] : null]))];
        $d['meta'] = ['period' => isset($per['start']) ? self::date($per['start']).' to '.self::date($per['end']) : '', 'job' => (string) ($e['job_title'] ?? ''), 'run' => $run->number ?? ''];
        $d['tables'] = ['earnings' => ['rows' => $m(['earning'])], 'deductions' => ['rows' => $m(['statutory', 'deduction'])]];
        $d['totals'] = ['gross' => self::money($s->gross_cents), 'deductions' => self::money($s->gross_cents - $s->net_cents), 'net' => self::money($s->net_cents)];
        $d['total_cents'] = (int) $s->net_cents;
        $d['all_sites'] = true;
        $d['notes'] = 'Taxable pay '.self::money($s->taxable_cents).'. Employer contributions (not deducted from you): NSSF '.self::money($s->nssf_employer_cents).', housing levy '.self::money($s->housing_employer_cents).'.';

        return $d;
    }

    private static function rota(int $siteId, ?Request $r): array
    {
        $site = Site::findOrFail($siteId);
        $start = Carbon::parse($r?->query('week') ?: now())->startOfWeek();
        $end = $start->copy()->addDays(6);
        $shifts = DB::table('rota_shifts')->where('site_id', $site->id)->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])->where('status', '!=', 'cancelled')->get();
        $emps = Employee::whereIn('id', $shifts->pluck('employee_id')->unique())->orderBy('display_name')->get();
        $titles = DB::table('job_titles')->pluck('name', 'id');
        $rows = [];
        foreach ($emps as $e) {
            $row = ['employee' => $e->display_name, 'job' => (string) ($titles[$e->job_title_id] ?? '')];
            $hours = 0;
            for ($i = 0; $i < 7; $i++) {
                $day = $start->copy()->addDays($i)->toDateString();
                $cells = $shifts->where('employee_id', $e->id)->filter(fn ($s) => substr((string) $s->work_date, 0, 10) === $day);
                $row['d'.$i] = $cells->map(fn ($s) => substr($s->start_time, 0, 5).'-'.substr($s->end_time, 0, 5))->implode("\n");
                foreach ($cells as $s) {
                    $a = Carbon::parse($s->start_time);
                    $b = Carbon::parse($s->end_time);
                    $hours += max(0, ($b->lt($a) ? $b->addDay() : $b)->diffInMinutes($a, true) - (int) $s->break_minutes) / 60;
                }
            }
            $row['hours'] = self::qty(round($hours, 2));
            $rows[] = $row;
        }
        $d = self::base($site->code.' '.$start->format('o-\WW'), null, $start, $site);
        $d['meta'] = ['site' => $site->name, 'week' => $start->format('j M').' - '.$end->format('j M Y')];
        $d['tables']['grid'] = ['rows' => $rows, 'labels' => collect(range(0, 6))->mapWithKeys(fn ($i) => ['d'.$i => $start->copy()->addDays($i)->format('D j')])->all()];

        return $d;
    }

    // ---- banqueting ----

    private static function eventLines(array $lines, int $guests): array
    {
        return collect($lines)->map(function ($l) use ($guests) {
            $q = (float) ($l['qty'] ?? 1) * (! empty($l['per_guest']) ? max(1, $guests) : 1);

            return ['description' => $l['description'] ?? '', 'qty' => self::qty($q), 'unit_price' => self::money($l['unit_price_cents'] ?? 0), 'amount' => self::money($l['net_cents'] ?? round($q * ($l['unit_price_cents'] ?? 0)))];
        })->all();
    }

    private static function eventParty(Event $e): array
    {
        $c = $e->customer_id ? Customer::find($e->customer_id) : null;

        return array_values(array_filter([$c->display_name ?? null, $c?->number]));
    }

    private static function eventQuote(int $id): array
    {
        $q = EventQuote::findOrFail($id);
        $e = Event::findOrFail($q->event_id);
        $site = Site::find($e->site_id);
        $d = self::base($e->number.'-Q'.$q->version, $q->status, $q->created_at, $site, ['total_cents' => (int) $q->total_cents]);
        $d['parties'] = ['customer' => self::eventParty($e)];
        $d['meta'] = ['event' => $e->name, 'when' => self::date($e->starts_at, 'D j M Y, H:i'), 'guests' => (string) $q->guests, 'valid_until' => self::date($q->valid_until)];
        $d['tables']['lines'] = ['rows' => self::eventLines((array) $q->lines, (int) $q->guests)];
        $d['totals'] = ['subtotal' => self::money($q->subtotal_cents), 'tax' => self::money($q->tax_cents), 'total' => self::money($q->total_cents)];

        return $d;
    }

    private static function eventInvoice(int $id): array
    {
        $i = EventInvoice::findOrFail($id);
        $e = Event::findOrFail($i->event_id);
        $site = Site::find($i->site_id);
        $d = self::base($i->number, null, $i->invoice_date, $site, ['total_cents' => (int) $i->charged_to_account_cents ?: (int) $i->total_cents]);
        $d['parties'] = ['customer' => self::eventParty($e)];
        $d['meta'] = ['event' => $e->name.' ('.$e->number.')', 'invoice_date' => self::date($i->invoice_date), 'guests' => (string) $i->guests_billed];
        $d['tables']['lines'] = ['rows' => self::eventLines((array) $i->lines, 1)];
        $d['totals'] = ['subtotal' => self::money($i->subtotal_cents), 'tax' => self::money($i->tax_cents), 'total' => self::money($i->total_cents), 'deposits' => self::money($i->deposits_applied_cents),
            'account' => self::money($i->charged_to_account_cents), 'balance' => self::money(max(0, $i->total_cents - $i->deposits_applied_cents))];

        return $d;
    }

    private static function ticketOrder(int $id): array
    {
        $o = TicketOrder::findOrFail($id);
        $e = Event::find($o->event_id);
        $site = Site::find($o->site_id);
        $types = DB::table('ticket_types')->where('event_id', $o->event_id)->pluck('name', 'id');
        $rows = DB::table('tickets')->where('ticket_order_id', $o->id)->get()->groupBy('ticket_type_id')->map(fn ($g, $tid) => ['description' => $types[$tid] ?? 'Ticket', 'qty' => (string) $g->count(), 'amount' => self::money($g->sum('price_cents'))])->values()->all();
        $d = self::base($o->number, $o->status, $o->paid_at ?: $o->created_at, $site, ['total_cents' => (int) $o->total_cents]);
        $d['parties'] = ['buyer' => array_values(array_filter([$o->buyer_name, $o->phone, $o->email]))];
        $d['meta'] = ['event' => $e->name ?? '', 'method' => (string) $o->method, 'reference' => (string) $o->reference, 'status' => self::status($o->status)];
        $d['tables']['lines'] = ['rows' => $rows];
        $d['totals'] = ['total' => self::money($o->total_cents)];

        return $d;
    }

    // ---- sales ----

    private static function tillShift(int $id): array
    {
        $s = Shift::findOrFail($id);
        $site = Site::find($s->site_id);
        $d = self::base('SHIFT-'.$s->id, $s->status, $s->opened_at, $site);
        $d['parties'] = [];
        $d['meta'] = ['site' => $site->name ?? '', 'cashier' => (string) $s->cashier, 'opened' => self::date($s->opened_at, 'j M Y H:i'), 'closed' => self::date($s->closed_at, 'j M Y H:i'), 'status' => self::status($s->status)];
        $d['tables']['cash'] = ['rows' => [['label' => 'Opening float', 'amount' => self::money($s->opening_cents)], ['label' => 'Expected in drawer', 'amount' => self::money($s->expected_cents)],
            ['label' => 'Counted', 'amount' => $s->counted_cents === null ? '' : self::money($s->counted_cents)]]];
        $d['totals'] = ['variance' => $s->variance_cents === null ? '' : self::money($s->variance_cents)];
        $d['notes'] = trim($s->open_note.' '.$s->close_note) ?: null;

        return $d;
    }
}
