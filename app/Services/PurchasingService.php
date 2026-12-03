<?php

namespace App\Services;

use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Setting;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Suppliers, stock items, purchase orders, goods receiving and the stock ledger.
 *
 * A purchase order moves only along TRANSITIONS; every move is audited with who, when and why. Receiving is idempotent (a request key), cannot
 * exceed what is still outstanding on a line, and writes append-only ledger rows at the agreed cost, so stock on hand is always the sum of the
 * ledger and past costs never change.
 */
class PurchasingService
{
    public const UNITS = ['each' => 'each', 'kg' => 'kg', 'g' => 'g', 'l' => 'l', 'ml' => 'ml', 'case' => 'case', 'bottle' => 'bottle', 'pack' => 'pack'];

    /** action => [allowed from statuses, resulting status, permission, needs a reason] */
    public const TRANSITIONS = [
        'submit' => [['draft'], 'submitted', 'purchasing.manage', false],
        'approve' => [['submitted'], 'approved', 'purchasing.approve', false],
        'reject' => [['submitted'], 'draft', 'purchasing.approve', true],
        'cancel' => [['draft', 'submitted', 'approved'], 'cancelled', 'purchasing.manage', true],
        'close' => [['partially_received'], 'closed', 'purchasing.manage', true],
    ];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    /** Price-control warnings from the last saved order (warn level). @var list<string> */
    public array $warnings = [];

    public function saveSupplier(User $by, ?Supplier $s, array $in): Supplier
    {
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            $this->fail('name', 'Enter the supplier name (up to 120 characters).');
        }
        if (Supplier::where('name', $name)->when($s, fn ($q) => $q->where('id', '!=', $s->id))->exists()) {
            $this->fail('name', 'A supplier with that name already exists.');
        }
        $email = trim((string) ($in['email'] ?? ''));
        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->fail('email', 'That email address is not valid.');
        }
        $terms = (int) ($in['payment_terms_days'] ?? 0);
        if ($terms < 0 || $terms > 365) {
            $this->fail('payment_terms_days', 'Payment terms must be 0 to 365 days.');
        }
        $wd = ($in['payment_weekday'] ?? '') === '' ? null : (int) $in['payment_weekday'];
        if ($wd !== null && ($wd < 1 || $wd > 7)) {
            $this->fail('payment_weekday', 'Choose a weekday from the list.');
        }
        $pc = (string) ($in['price_control'] ?? 'off');
        if (! isset(SupplierTerms::CONTROLS[$pc])) {
            $this->fail('price_control', 'Choose a price control from the list.');
        }
        $data = ['name' => $name, 'contact' => trim((string) ($in['contact'] ?? '')) ?: null, 'email' => $email ?: null, 'phone' => trim((string) ($in['phone'] ?? '')) ?: null,
            'payment_terms_days' => $terms, 'payment_weekday' => $wd, 'price_control' => $pc, 'is_active' => ! array_key_exists('is_active', $in) || filter_var($in['is_active'], FILTER_VALIDATE_BOOLEAN)];
        if (array_key_exists('tax_pin', $in)) {                 // the tax fields come with the supplier form; callers that omit one leave it alone
            $pin = strtoupper(trim((string) $in['tax_pin']));
            if ($pin !== '' && ! preg_match('/^[A-Z0-9]{9,15}$/', $pin)) {
                $this->fail('tax_pin', 'A tax PIN is 9 to 15 letters and digits, like A123456789Z.');
            }
            $data['tax_pin'] = $pin ?: null;
        }
        if (array_key_exists('vat_exempt', $in) || array_key_exists('tax_pin', $in)) {   // an unticked box is simply absent from the form
            $data['vat_exempt'] = filter_var($in['vat_exempt'] ?? false, FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('wht_code_id', $in)) {
            $wht = ($in['wht_code_id'] ?? '') === '' ? null : (int) $in['wht_code_id'];
            if ($wht !== null && ! \App\Models\TaxCode::where('id', $wht)->where('kind', 'wht')->exists()) {
                $this->fail('wht_code_id', 'Choose a withholding code from the list.');
            }
            $data['wht_code_id'] = $wht;
        }
        $before = $s?->only(array_keys($data));
        $s = $s ? tap($s)->update($data) : Supplier::create($data);
        Audit::record($before ? 'supplier.update' : 'supplier.create', 'supplier', $s->id, $before, $data);

        return $s;
    }

    public function saveStockItem(User $by, ?StockItem $i, array $in): StockItem
    {
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        $name = trim((string) ($in['name'] ?? ''));
        if ($code === '' && ! $i) {
            $code = $this->nextCode();                 // "Generate SKU": a blank code on a new item is made for you
        }
        if (! preg_match('/^[A-Z0-9][A-Z0-9_-]{0,39}$/', $code)) {
            $this->fail('code', 'The code is letters, digits, - or _ (up to 40).');
        }
        if ($name === '' || mb_strlen($name) > 120) {
            $this->fail('name', 'Enter the item name.');
        }
        if (! isset(self::UNITS[$in['unit'] ?? ''])) {
            $this->fail('unit', 'Choose a unit.');
        }
        if (StockItem::where('code', $code)->when($i, fn ($q) => $q->where('id', '!=', $i->id))->exists()) {
            $this->fail('code', 'That code is already used.');
        }
        $level = $in['reorder_level'] ?? 0;
        if ($level === '' || $level === null) {
            $level = 0;
        }
        if (! is_numeric($level) || $level < 0) {
            $this->fail('reorder_level', 'Reorder level must be zero or more.');
        }
        $data = ['code' => $code, 'name' => $name, 'unit' => $in['unit'], 'reorder_level' => round((float) $level, 3), 'is_active' => ! array_key_exists('is_active', $in) || filter_var($in['is_active'], FILTER_VALIDATE_BOOLEAN)];
        if (! $i && ! empty($in['generate_quick_code']) && trim((string) ($in['quick_code'] ?? '')) === '') {
            $in['quick_code'] = $this->nextQuickCode();   // "Generate quick code": the next free number, which is also the PLU of a scale barcode
        }
        $data += app(ItemMasterService::class)->extras($i, $in);   // master-data fields, only those that were sent
        $before = $i?->only(array_keys($data));
        $was = (bool) $i?->tracks_batches;
        $i = $i ? tap($i)->update($data) : StockItem::create($data);
        if ($i->tracks_batches && ! $was) {
            BatchService::backfill($i);
        }
        Audit::record($before ? 'stock_item.update' : 'stock_item.create', 'stock_item', $i->id, $before, $data);
        // The same name twice is allowed (two sizes, two suppliers' lines) but worth a second look.
        if (StockItem::where('id', '!=', $i->id)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            session()->flash('warn', "Another stock item is also called \"$name\". Check this is not a duplicate.");
        }

        return $i;
    }

    public function nextCode(): string
    {
        $n = (int) StockItem::max('id') + 1;
        do {
            $c = 'ITM-'.str_pad((string) $n++, 5, '0', STR_PAD_LEFT);
        } while (StockItem::where('code', $c)->exists());

        return $c;
    }

    public function nextQuickCode(): string
    {
        $used = StockItem::whereNotNull('quick_code')->pluck('quick_code')->filter(fn ($q) => ctype_digit((string) $q))->map(fn ($q) => (int) $q)->flip();
        for ($n = 1; $n <= 99999; $n++) {
            if (! isset($used[$n])) {
                return (string) $n;
            }
        }
        $this->fail('quick_code', 'No free quick code is left.');
    }

    /** @param list<array{stock_item_id: mixed, qty: mixed, unit_cost: mixed}> $lines */
    private function cleanLines(array $lines): array
    {
        $out = [];
        $seen = [];
        foreach ($lines as $n => $l) {
            if (($l['stock_item_id'] ?? '') === '' && ($l['qty'] ?? '') === '') {
                continue;   // an empty form row
            }
            $row = 'lines.'.$n;
            $item = StockItem::find((int) ($l['stock_item_id'] ?? 0));
            if (! $item || ! $item->is_active) {
                $this->fail($row, 'Line '.($n + 1).': choose an active stock item.');
            }
            if (isset($seen[$item->id])) {
                $this->fail($row, "Line ".($n + 1).": {$item->name} is already on the order.");
            }
            $seen[$item->id] = true;
            if (! is_numeric($l['qty'] ?? null) || (float) $l['qty'] <= 0 || (float) $l['qty'] > 1000000) {
                $this->fail($row, "Line ".($n + 1).": the quantity must be more than zero.");
            }
            if (! is_numeric($l['unit_cost'] ?? null) || (float) $l['unit_cost'] < 0 || (float) $l['unit_cost'] > 100000000) {
                $this->fail($row, "Line ".($n + 1).": enter the unit cost (zero or more).");
            }
            $qty = round((float) $l['qty'], 3);
            $std = (int) round((float) $l['unit_cost'] * 100);
            $dtype = ($l['discount_type'] ?? '') !== '' ? (string) $l['discount_type'] : null;
            $dval = ($l['discount_value'] ?? '') !== '' ? $l['discount_value'] : null;
            if ($dtype && $dval !== null && (float) $dval > 0 && ! config('backoffice.purchase_adjustments.allow_discounts', true)) {
                $this->fail($row, 'Line '.($n + 1).': discounts on purchase lines are switched off.');
            }
            $d = PurchaseAdjustmentService::lineDiscount($qty, $std, $dtype, $dval);
            // unit_cost_cents is what stock is received and costed at (the discounted unit cost); the standard price and the discount stay on the line.
            $out[] = ['stock_item_id' => $item->id, 'qty' => $qty, 'unit_cost_cents' => $d['unit'], 'standard_unit_cost_cents' => $std,
                'discount_type' => $d['discount'] > 0 ? $dtype : null, 'discount_value' => $d['discount'] > 0 ? (float) $dval : null, 'discount_cents' => $d['discount']];
        }
        if (! $out) {
            $this->fail('lines', 'Add at least one line.');
        }

        return $out;
    }

    private function site(User $u, int $siteId): void
    {
        if (! $u->canSeeSite($siteId)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
    }

    /** For screens: a page of an order at another site is a plain 403. */
    public function visible(User $u, PurchaseOrder $po): void
    {
        abort_unless($u->canSeeSite($po->site_id), 403, 'That site is not available to you.');
    }

    /** Create a draft, or replace the lines of an existing draft (a draft is the only editable state). */
    public function saveOrder(User $by, ?PurchaseOrder $po, int $siteId, int $supplierId, array $lines, ?string $expected, ?string $notes): PurchaseOrder
    {
        $this->site($by, $siteId);
        $sup = Supplier::find($supplierId);
        if (! $sup || ! $sup->is_active) {
            $this->fail('supplier_id', 'Choose an active supplier.');
        }
        if ($expected && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $expected)) {
            $this->fail('expected_date', 'Use a date like 2026-12-31.');
        }
        $clean = $this->cleanLines($lines);
        $this->warnings = [];
        $warnings = [];
        foreach ($clean as $l) {
            $chk = SupplierTerms::priceCheck($sup, $l['stock_item_id'], $l['standard_unit_cost_cents']);   // the discount is one-off: the standard price is what is checked
            $name = StockItem::whereKey($l['stock_item_id'])->value('name');
            if ($chk['level'] === 'block') {
                $this->fail('lines', "$name $chk[message]");
            }
            $chk['level'] === 'warn' && $warnings[] = "$name $chk[message]";
        }

        return DB::transaction(function () use ($by, $po, $siteId, $sup, $clean, $expected, $notes, $warnings) {
            if ($po) {
                $po = PurchaseOrder::lockForUpdate()->findOrFail($po->id);
                $this->site($by, $po->site_id);
                if ($po->status !== 'draft') {
                    throw new ApiError('Only a draft can be edited.', 'BAD_STATE', 409);
                }
                $po->update(['site_id' => $siteId, 'supplier_id' => $sup->id, 'expected_date' => $expected ?: null, 'notes' => $notes ? mb_substr($notes, 0, 500) : null]);
                $po->lines()->delete();
            } else {
                $po = PurchaseOrder::create(['site_id' => $siteId, 'supplier_id' => $sup->id, 'status' => 'draft', 'expected_date' => $expected ?: null, 'notes' => $notes ? mb_substr($notes, 0, 500) : null, 'created_by' => $by->id]);
                $po->update(['number' => 'PO-'.str_pad((string) $po->id, 5, '0', STR_PAD_LEFT)]);
            }
            foreach ($clean as $l) {
                $po->lines()->create($l);
            }
            Audit::record($po->wasRecentlyCreated ? 'po.create' : 'po.update', 'purchase_order', $po->id, null, ['number' => $po->number, 'lines' => count($clean), 'total_cents' => $po->load('lines')->totalCents()], null, $siteId);

            $po->load('lines');
            $this->warnings = $warnings;

            return $po;
        });
    }

    public function transition(User $by, PurchaseOrder $po, string $action, ?string $reason = null): PurchaseOrder
    {
        $t = self::TRANSITIONS[$action] ?? throw new ApiError('Unknown action.', 'BAD_ACTION', 422);
        [$from, $to, $perm, $needsReason] = $t;
        if (! $by->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $reason = trim((string) $reason);
        if ($needsReason && $reason === '') {
            $this->fail('reason', 'Give a reason.');
        }

        $done = DB::transaction(function () use ($by, $po, $action, $from, $to, $reason) {
            $po = PurchaseOrder::lockForUpdate()->findOrFail($po->id);
            $this->site($by, $po->site_id);
            if (! in_array($po->status, $from, true)) {
                throw new ApiError("A {$po->status} order cannot be {$action}ed.", 'BAD_STATE', 409);
            }
            if ($action === 'cancel' && $po->lines()->where('received_qty', '>', 0)->exists()) {
                throw new ApiError('Goods were already received on this order; close it instead.', 'BAD_STATE', 409);
            }
            if ($action === 'approve' && Setting::needsSecond($by) && (int) $po->created_by === $by->id) {
                throw new ApiError('The person who made the order cannot approve it.', 'SELF_APPROVAL', 403);
            }
            $before = ['status' => $po->status];
            $upd = ['status' => $to, 'status_reason' => $reason ?: null];
            if ($action === 'approve') {
                $upd += ['approved_by' => $by->id, 'approved_at' => now()];
            }
            $po->update($upd);
            Audit::record("po.$action", 'purchase_order', $po->id, $before, ['status' => $to], $reason ?: null, $po->site_id);

            return $po;
        });
        if ($action === 'submit') {
            \App\Services\Push\Notifier::needsDecision('purchasing.approve', $done->site_id, $by->id, 'po.submitted', 'Purchase order to approve', ($done->number ?: 'An order').' is waiting.', ['type' => 'po', 'id' => $done->id]);
        }

        return $done;
    }

    /**
     * Receive goods. $qtys is purchase_order_line id => quantity delivered now. Replaying the same $key returns the first receipt untouched.
     *
     * @return array{receipt: GoodsReceipt, replayed: bool}
     */
    public function receive(User $by, PurchaseOrder $po, string $key, array $qtys, ?string $reference, ?string $notes, array $batch = []): array
    {
        if (! $by->allows('stock.receive')) {
            throw new ApiError('You are not allowed to receive goods.', 'FORBIDDEN', 403);
        }
        $key = trim($key);
        if ($key === '' || strlen($key) > 64) {
            $this->fail('key', 'The request key is missing; reload the page.');
        }
        if ($old = GoodsReceipt::where('request_key', $key)->first()) {
            if ($old->purchase_order_id !== $po->id) {
                throw new ApiError('That request key belongs to another order.', 'KEY_REUSED', 409);
            }

            return ['receipt' => $old, 'replayed' => true];
        }

        return DB::transaction(function () use ($by, $po, $key, $qtys, $reference, $notes, $batch) {
            $po = PurchaseOrder::lockForUpdate()->findOrFail($po->id);
            $this->site($by, $po->site_id);
            if (! in_array($po->status, ['approved', 'partially_received'], true)) {
                throw new ApiError("A {$po->status} order cannot receive goods.", 'BAD_STATE', 409);
            }
            $lines = PurchaseOrderLine::where('purchase_order_id', $po->id)->lockForUpdate()->get()->keyBy('id');
            $take = [];
            foreach ($qtys as $lineId => $q) {
                if ($q === '' || $q === null) {
                    continue;
                }
                $line = $lines[(int) $lineId] ?? $this->fail('qty', 'A line does not belong to this order.');
                if (! is_numeric($q) || (float) $q < 0) {
                    $this->fail('qty', 'Quantities must be numbers, zero or more.');
                }
                $q = round((float) $q, 3);
                if ($q == 0.0) {
                    continue;
                }
                $left = round($line->qty - $line->received_qty, 3);
                if ($q > $left) {
                    throw new ApiError("Only {$left} is still outstanding on that line; you entered {$q}.", 'OVER_RECEIPT', 422);
                }
                $take[(int) $lineId] = $q;
            }
            if (! $take) {
                $this->fail('qty', 'Enter a quantity for at least one line.');
            }
            $rc = GoodsReceipt::create(['purchase_order_id' => $po->id, 'site_id' => $po->site_id, 'request_key' => $key, 'reference' => $reference ? mb_substr(trim($reference), 0, 80) : null,
                'notes' => $notes ? mb_substr(trim($notes), 0, 255) : null, 'received_by' => $by->id]);
            $bs = app(BatchService::class);
            foreach ($take as $lineId => $q) {
                $line = $lines[$lineId];
                $item = StockItem::findOrFail($line->stock_item_id);
                $b = $bs->checkDelivery($item, (array) ($batch[$lineId] ?? []), 'GRN'.$rc->id.'-'.$lineId);
                DB::table('goods_receipt_lines')->insert(['goods_receipt_id' => $rc->id, 'purchase_order_line_id' => $lineId, 'stock_item_id' => $line->stock_item_id, 'qty' => $q, 'unit_cost_cents' => $line->unit_cost_cents,
                    'batch_no' => $b['batch_no'], 'expiry_date' => $b['expiry_date'], 'temperature_c' => $b['temperature_c'], 'temp_note' => $b['note']]);
                $line->update(['received_qty' => round($line->received_qty + $q, 3)]);
                PurchaseAdjustmentService::recordPrice($po, $rc->id, $line, $q);
                BatchService::with($b + ['goods_receipt_id' => $rc->id], fn () => StockLedger::create(['site_id' => $po->site_id, 'stock_item_id' => $line->stock_item_id, 'qty' => $q, 'unit_cost_cents' => $line->unit_cost_cents, 'type' => 'receipt',
                    'ref_type' => 'goods_receipt', 'ref_id' => $rc->id, 'user_id' => $by->id]));
            }
            $done = $lines->every(fn ($l) => round($l->fresh()->qty - $l->fresh()->received_qty, 3) <= 0);
            $po->update(['status' => $done ? 'received' : 'partially_received']);
            Audit::record('po.receive', 'purchase_order', $po->id, null, ['receipt' => $rc->id, 'lines' => count($take), 'status' => $po->status, 'reference' => $rc->reference], null, $po->site_id);

            return ['receipt' => $rc, 'replayed' => false];
        });
    }

    /** Waste (stock leaves) or a correction (either way) with a mandatory reason. Stock cannot be taken below zero. */
    public function move(User $by, int $siteId, int $itemId, string $type, float|string $qty, string $reason): StockLedger
    {
        if (! $by->allows('stock.adjust')) {
            throw new ApiError('You are not allowed to adjust stock.', 'FORBIDDEN', 403);
        }
        $this->site($by, $siteId);
        if (! in_array($type, ['waste', 'adjustment'], true)) {
            $this->fail('type', 'Choose waste or adjustment.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('reason', 'Give a reason.');
        }
        if (! is_numeric($qty) || (float) $qty == 0.0 || abs((float) $qty) > 1000000) {
            $this->fail('qty', 'Enter a quantity (not zero).');
        }
        $q = round((float) $qty, 3);
        if ($type === 'waste') {
            $q = -abs($q);   // waste always removes stock
        }
        $item = StockItem::find($itemId) ?? $this->fail('stock_item_id', 'Choose a stock item.');

        return DB::transaction(function () use ($by, $siteId, $item, $type, $q, $reason) {
            $have = (float) StockLedger::where('site_id', $siteId)->where('stock_item_id', $item->id)->sum('qty');
            if ($have + $q < -0.0005 && ! (Setting::get('negative_stock') === 'allow' && $by->allows('stock.negative'))) {
                throw new ApiError("Only {$have} {$item->unit} of {$item->name} on hand; that would take it below zero.", 'BELOW_ZERO', 422);
            }
            $row = StockLedger::create(['site_id' => $siteId, 'stock_item_id' => $item->id, 'qty' => $q, 'type' => $type, 'reason' => mb_substr($reason, 0, 255), 'user_id' => $by->id]);
            Audit::record("stock.$type", 'stock_item', $item->id, ['on_hand' => $have], ['on_hand' => round($have + $q, 3)], $reason, $siteId);

            return $row;
        });
    }

    /** @return list<array{id: int, code: string, name: string, unit: string, on_hand: float, reorder_level: float, low: bool, value_cents: int}> */
    public function onHand(User $u, int $siteId): array
    {
        $this->site($u, $siteId);
        $sum = \App\Models\StockBalance::whereIn('storage_id', \App\Models\Storage::where('site_id', $siteId)->select('id'))->selectRaw('stock_item_id, SUM(qty) as q, SUM(qty * avg_cost) as v')->groupBy('stock_item_id')->get()->keyBy('stock_item_id');

        return StockItem::where('is_active', true)->orderBy('name')->get()->map(function ($i) use ($sum) {
            $q = round((float) ($sum[$i->id]->q ?? 0), 3);

            return ['id' => $i->id, 'group_id' => (int) $i->stock_group_id, 'code' => $i->code, 'name' => $i->name, 'unit' => $i->unit, 'on_hand' => $q, 'reorder_level' => $i->reorder_level, 'low' => $i->reorder_level > 0 && $q <= $i->reorder_level,
                'value_cents' => (int) round((float) ($sum[$i->id]->v ?? 0))];
        })->all();
    }
}
