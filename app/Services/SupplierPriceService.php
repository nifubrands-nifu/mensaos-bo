<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Models\SupplierPriceList;
use App\Models\SupplierPriceListLine;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Supplier price lists: agreed prices per base unit with an effective date. A list is drafted, submitted and approved (by someone else when a
 * second approver is required); an approved list is never edited, only ended. The price in force for a supplier and item on a date comes from the
 * latest approved list that has the item and has started and not ended. Purchase order price control reads it.
 */
class SupplierPriceService
{
    public const STATUSES = ['draft' => 'Draft', 'submitted' => 'Submitted', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function bad(string $msg): never
    {
        throw new ApiError($msg, 'BAD_STATE', 409);
    }

    private static function date(mixed $v, string $field): string
    {
        $s = trim((string) $v);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) || ! checkdate((int) substr($s, 5, 2), (int) substr($s, 8, 2), (int) substr($s, 0, 4))) {
            throw ValidationException::withMessages([$field => 'Use a date like 2026-12-31.']);
        }

        return $s;
    }

    /** @param list<array{stock_item_id: mixed, price: mixed, min_qty?: mixed, supplier_code?: mixed}> $lines */
    private function cleanLines(array $lines): array
    {
        $out = [];
        $seen = [];
        foreach (array_values($lines) as $n => $l) {
            if (($l['stock_item_id'] ?? '') === '' && ($l['price'] ?? '') === '') {
                continue;
            }
            $row = 'lines.'.$n;
            $item = StockItem::find((int) ($l['stock_item_id'] ?? 0));
            if (! $item || ! $item->is_active) {
                $this->fail($row, 'Line '.($n + 1).': choose an active stock item.');
            }
            if (isset($seen[$item->id])) {
                $this->fail($row, 'Line '.($n + 1).": {$item->name} is on the list twice.");
            }
            $seen[$item->id] = true;
            $p = trim(str_replace(',', '', (string) ($l['price'] ?? '')));
            if (! preg_match('/^\d{1,9}(\.\d{1,4})?$/', $p) || (float) $p <= 0) {
                $this->fail($row, 'Line '.($n + 1).': enter the price per '.$item->unit.' (above zero).');
            }
            $min = ($l['min_qty'] ?? '') === '' ? 0 : $l['min_qty'];
            if (! is_numeric($min) || (float) $min < 0 || (float) $min > 1000000) {
                $this->fail($row, 'Line '.($n + 1).': the minimum quantity is zero or more.');
            }
            $code = trim((string) ($l['supplier_code'] ?? ''));
            if (mb_strlen($code) > 60) {
                $this->fail($row, 'Line '.($n + 1).': the supplier code is too long.');
            }
            $out[] = ['stock_item_id' => $item->id, 'price_cents' => (int) round((float) $p * 100), 'min_qty' => round((float) $min, 3), 'supplier_code' => $code ?: null];
        }
        if (! $out) {
            $this->fail('lines', 'Add at least one price.');
        }

        return $out;
    }

    public function save(User $by, ?SupplierPriceList $list, int $supplierId, string $name, mixed $effectiveFrom, ?string $note, array $lines): SupplierPriceList
    {
        $this->need($by, 'purchasing.manage');
        $sup = Supplier::find($supplierId);
        if (! $sup || ! $sup->is_active) {
            $this->fail('supplier_id', 'Choose an active supplier.');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            $this->fail('name', 'Name the list (up to 100 characters).');
        }
        $from = self::date($effectiveFrom, 'effective_from');
        if ($from < now()->toDateString()) {
            $this->fail('effective_from', 'A list cannot start in the past.');
        }
        $clean = $this->cleanLines($lines);

        return DB::transaction(function () use ($by, $list, $sup, $name, $from, $note, $clean) {
            $data = ['supplier_id' => $sup->id, 'name' => $name, 'effective_from' => $from, 'note' => $note ? mb_substr(trim($note), 0, 255) : null];
            if ($list) {
                $list = SupplierPriceList::lockForUpdate()->findOrFail($list->id);
                if ($list->status !== 'draft') {
                    $this->bad('Only a draft can be edited. An approved list is ended and a new one made.');
                }
                $list->update($data);
                $list->lines()->delete();
            } else {
                $list = SupplierPriceList::create($data + ['status' => 'draft', 'created_by' => $by->id]);
                $list->update(['number' => 'SPL-'.str_pad((string) $list->id, 5, '0', STR_PAD_LEFT)]);
            }
            foreach ($clean as $l) {
                $list->lines()->create($l);
            }
            Audit::record('pricelist.save', 'supplier_price_list', $list->id, null, ['number' => $list->number, 'supplier' => $sup->name, 'from' => $from, 'lines' => count($clean)]);

            return $list;
        });
    }

    /** submit | approve | reject | cancel | end */
    public function act(User $by, SupplierPriceList $list, string $action, ?string $reason = null, mixed $endDate = null): SupplierPriceList
    {
        $perm = in_array($action, ['approve', 'reject', 'end'], true) ? 'purchasing.approve' : 'purchasing.manage';
        if (! in_array($action, ['submit', 'approve', 'reject', 'cancel', 'end'], true)) {
            throw new ApiError('Unknown action.', 'BAD_ACTION', 422);
        }
        $this->need($by, $perm);
        $reason = trim((string) $reason);
        if (in_array($action, ['reject', 'cancel', 'end'], true) && $reason === '') {
            $this->fail('reason', 'Give a reason.');
        }

        $done = DB::transaction(function () use ($by, $list, $action, $reason, $endDate) {
            $list = SupplierPriceList::lockForUpdate()->findOrFail($list->id);
            $before = ['status' => $list->status];
            switch ($action) {
                case 'submit':
                    $list->status === 'draft' || $this->bad("A {$list->status} list cannot be submitted.");
                    $list->lines()->exists() || $this->fail('lines', 'The list has no prices.');
                    $list->update(['status' => 'submitted']);
                    break;
                case 'approve':
                    $list->status === 'submitted' || $this->bad("A {$list->status} list cannot be approved.");
                    if (Setting::needsSecond($by) && (int) $list->created_by === $by->id) {
                        throw new ApiError('Another person must approve a list you made.', 'SELF_APPROVAL', 403);
                    }
                    if ($list->effective_from->toDateString() < now()->toDateString()) {
                        $this->bad('The start date has passed. Edit the draft with a new start date and submit again.');
                    }
                    $list->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now()]);
                    break;
                case 'reject':
                    $list->status === 'submitted' || $this->bad("A {$list->status} list cannot be rejected.");
                    $list->update(['status' => 'rejected', 'status_reason' => mb_substr($reason, 0, 255)]);
                    break;
                case 'cancel':
                    in_array($list->status, ['draft', 'submitted'], true) || $this->bad("A {$list->status} list cannot be cancelled.");
                    $list->update(['status' => 'cancelled', 'status_reason' => mb_substr($reason, 0, 255)]);
                    break;
                case 'end':
                    $list->status === 'approved' || $this->bad('Only an approved list can be ended.');
                    $to = self::date($endDate ?: now()->toDateString(), 'effective_to');
                    if ($to < $list->effective_from->toDateString()) {
                        $this->fail('effective_to', 'The end date is before the list starts.');
                    }
                    if ($list->effective_to && $list->effective_to->toDateString() <= $to) {
                        $this->bad('The list already ends on '.$list->effective_to->toDateString().'.');
                    }
                    $list->update(['effective_to' => $to, 'status_reason' => mb_substr($reason, 0, 255)]);
                    break;
            }
            Audit::record('pricelist.'.$action, 'supplier_price_list', $list->id, $before, ['status' => $list->status, 'effective_to' => $list->effective_to?->toDateString()], $reason ?: null);

            return $list;
        });
        if (in_array($action, ['approve', 'end'], true)) {                  // an agreed price changed: re-cost every menu item that uses these goods
            try {
                app(RecipeCostingService::class)->recalcForStock($done->lines()->pluck('stock_item_id')->all(), 'supplier_price', 'Price list '.$done->number.($action === 'approve' ? ' approved' : ' ended'));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $done;
    }

    /** The cheapest agreed price (cents per base unit) among the suppliers whose approved lists are in force today, or null. */
    public function agreedToday(int $itemId): ?float
    {
        $date = now()->toDateString();
        $best = null;
        $suppliers = SupplierPriceListLine::query()->join('supplier_price_lists as l', 'l.id', '=', 'supplier_price_list_lines.supplier_price_list_id')->where('supplier_price_list_lines.stock_item_id', $itemId)
            ->where('l.status', 'approved')->where('l.effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('l.effective_to')->orWhere('l.effective_to', '>=', $date))->distinct()->pluck('l.supplier_id');
        foreach ($suppliers as $sid) {
            $p = $this->priceOn((int) $sid, $itemId, $date);
            $p && ($best === null || $p['price_cents'] < $best) && $best = (float) $p['price_cents'];
        }

        return $best;
    }

    /** The agreed price (cents per base unit) in force for a supplier and item on a date. */
    public function priceOn(int $supplierId, int $itemId, ?string $date = null): ?array
    {
        $date ??= now()->toDateString();
        $row = SupplierPriceListLine::query()->join('supplier_price_lists as l', 'l.id', '=', 'supplier_price_list_lines.supplier_price_list_id')
            ->where('l.supplier_id', $supplierId)->where('supplier_price_list_lines.stock_item_id', $itemId)->where('l.status', 'approved')
            ->where('l.effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('l.effective_to')->orWhere('l.effective_to', '>=', $date))
            ->orderByDesc('l.effective_from')->orderByDesc('l.id')->first(['supplier_price_list_lines.price_cents', 'supplier_price_list_lines.min_qty', 'supplier_price_list_lines.supplier_code', 'l.id as list_id', 'l.number']);

        return $row ? ['price_cents' => (int) $row->price_cents, 'min_qty' => (float) $row->min_qty, 'supplier_code' => $row->supplier_code, 'list_id' => (int) $row->list_id, 'number' => $row->number] : null;
    }

    /** A new draft from an approved or older list, every price moved by a percentage (e.g. 5 for a 5% rise). */
    public function copy(User $by, SupplierPriceList $from, mixed $percent, mixed $effectiveFrom, ?string $name = null): SupplierPriceList
    {
        $this->need($by, 'purchasing.manage');
        $p = trim((string) $percent);
        if ($p === '') {
            $p = '0';
        }
        if (! preg_match('/^-?\d{1,3}(\.\d{1,2})?$/', $p) || (float) $p < -90 || (float) $p > 300) {
            $this->fail('percent', 'Enter a percentage between -90 and 300.');
        }
        $lines = $from->lines()->get()->map(fn ($l) => ['stock_item_id' => $l->stock_item_id, 'price' => number_format(max(1, round($l->price_cents * (1 + (float) $p / 100))) / 100, 2, '.', ''), 'min_qty' => $l->min_qty, 'supplier_code' => $l->supplier_code])->all();

        return $this->save($by, null, $from->supplier_id, $name ?: mb_substr($from->name, 0, 90).' (new)', $effectiveFrom, 'Copied from '.$from->number.($p !== '0' ? " ($p%)" : ''), $lines);
    }

    /**
     * CSV with a header: item_code, price [, min_qty, supplier_code]. Every row is checked and the problems listed by row; nothing is saved unless all rows are good.
     *
     * @return array{list: ?SupplierPriceList, errors: list<array{row: int, message: string}>, rows: int}
     */
    public function import(User $by, int $supplierId, string $name, mixed $effectiveFrom, string $csv): array
    {
        $this->need($by, 'purchasing.manage');
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        rewind($handle);
        $head = fgetcsv($handle, 0, ',', '"', '');
        $cols = array_flip(array_map(fn ($h) => strtolower(trim((string) $h)), $head ?: []));
        if (! isset($cols['item_code'], $cols['price'])) {
            $this->fail('file', 'The first row must name the columns: item_code, price (and optionally min_qty, supplier_code).');
        }
        $errors = [];
        $lines = [];
        $seen = [];
        $n = 1;
        $items = StockItem::pluck('id', 'code');
        $active = StockItem::where('is_active', true)->pluck('id')->flip();
        while (($r = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $n++;
            if ($r === [null] || ! array_filter($r, fn ($c) => trim((string) $c) !== '')) {
                continue;
            }
            if ($n > 5001) {
                $errors[] = ['row' => $n, 'message' => 'Too many rows (the limit is 5000).'];
                break;
            }
            $code = trim((string) ($r[$cols['item_code']] ?? ''));
            $id = $items[$code] ?? null;
            if (! $id || ! isset($active[$id])) {
                $errors[] = ['row' => $n, 'message' => "Unknown or inactive item code \"$code\"."];
                continue;
            }
            if (isset($seen[$id])) {
                $errors[] = ['row' => $n, 'message' => "Item \"$code\" appears twice (first on row $seen[$id])."];
                continue;
            }
            $seen[$id] = $n;
            $line = ['stock_item_id' => $id, 'price' => $r[$cols['price']] ?? '', 'min_qty' => isset($cols['min_qty']) ? ($r[$cols['min_qty']] ?? '') : '', 'supplier_code' => isset($cols['supplier_code']) ? ($r[$cols['supplier_code']] ?? '') : ''];
            try {
                $this->cleanLines([$line]);
            } catch (ValidationException $e) {
                $errors[] = ['row' => $n, 'message' => preg_replace('/^Line 1: /', '', collect($e->errors())->flatten()->first())];
                continue;
            }
            $lines[] = $line;
        }
        fclose($handle);
        if ($errors || ! $lines) {
            $errors || $errors[] = ['row' => 1, 'message' => 'The file has no price rows.'];

            return ['list' => null, 'errors' => $errors, 'rows' => $n - 1];
        }

        return ['list' => $this->save($by, null, $supplierId, $name, $effectiveFrom, 'Imported from CSV', $lines), 'errors' => [], 'rows' => count($lines)];
    }

    public function csv(SupplierPriceList $list): string
    {
        $f = fopen('php://temp', 'r+');
        fputcsv($f, ['item_code', 'item', 'price', 'min_qty', 'supplier_code'], ',', '"', '');
        $items = StockItem::pluck('name', 'code');
        $codes = StockItem::pluck('code', 'id');
        foreach ($list->lines()->orderBy('id')->get() as $l) {
            fputcsv($f, [$codes[$l->stock_item_id] ?? '', BookingService::safe($items[$codes[$l->stock_item_id] ?? ''] ?? ''), number_format($l->price_cents / 100, 2, '.', ''), $l->min_qty + 0, BookingService::safe($l->supplier_code)], ',', '"', '');
        }
        rewind($f);

        return stream_get_contents($f);
    }

    /** Every item with a price in force on the date, each supplier's price side by side, and who is cheapest. */
    public function comparison(?string $date = null, ?int $supplierId = null): array
    {
        $date ??= now()->toDateString();
        $rows = [];
        $suppliers = Supplier::orderBy('name')->pluck('name', 'id');
        $pairs = SupplierPriceListLine::query()->join('supplier_price_lists as l', 'l.id', '=', 'supplier_price_list_lines.supplier_price_list_id')->where('l.status', 'approved')->where('l.effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('l.effective_to')->orWhere('l.effective_to', '>=', $date))->distinct()->get(['l.supplier_id', 'supplier_price_list_lines.stock_item_id']);
        foreach ($pairs as $p) {
            $price = $this->priceOn($p->supplier_id, $p->stock_item_id, $date);
            $rows[$p->stock_item_id][$p->supplier_id] = $price;
        }
        $items = StockItem::whereIn('id', array_keys($rows))->orderBy('name')->get(['id', 'name', 'code', 'unit']);
        $out = [];
        foreach ($items as $i) {
            $prices = $rows[$i->id];
            if ($supplierId && ! isset($prices[$supplierId])) {
                continue;
            }
            $cheapest = collect($prices)->sortBy('price_cents')->keys()->first();
            $out[] = ['item' => $i, 'prices' => $prices, 'cheapest' => count($prices) > 1 ? $cheapest : null];
        }

        return ['rows' => $out, 'suppliers' => $suppliers, 'date' => $date];
    }

    /** Price changes for one item over time, per supplier, from approved lists. */
    public function history(int $itemId): array
    {
        return SupplierPriceListLine::query()->join('supplier_price_lists as l', 'l.id', '=', 'supplier_price_list_lines.supplier_price_list_id')->where('l.status', 'approved')->where('supplier_price_list_lines.stock_item_id', $itemId)
            ->orderBy('l.supplier_id')->orderBy('l.effective_from')->get(['l.supplier_id', 'l.number', 'l.effective_from', 'l.effective_to', 'supplier_price_list_lines.price_cents'])->map(fn ($r) => [
                'supplier_id' => (int) $r->supplier_id, 'number' => $r->number, 'from' => (string) $r->effective_from, 'to' => $r->effective_to ? (string) $r->effective_to : null, 'price_cents' => (int) $r->price_cents])->all();
    }
}
