<?php

namespace App\Services;

use App\Models\ProductionLine;
use App\Models\ProductionOrder;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\StockSubstitution;
use App\Models\Storage;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Making things in house. Three kinds of document, all posted at once and all moving stock in one transaction:
 *  - production: a batch (or several) of a semi-finished item from its recipe in force today; ingredients leave at their average cost, the product comes in at the total cost / quantity made;
 *  - cooking: one item turns into another with a measured loss (raw to cooked); the cost moves to what came out;
 *  - apportion (butchery): one item is cut into several, the cost split by weight or by shares you give.
 * A posted document is never edited; it is voided with a reason, which puts every movement back (only while the product is still there to take out).
 * Substitution records that a recipe's ingredient was replaced by another on the day; the replacement leaves stock and the usage report shows both.
 */
class ProductionService
{
    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function allow(User $u, int $siteId): void
    {
        if (! $u->allows('stock.adjust')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if (! $u->canSeeSite($siteId)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
    }

    private function storage(int $siteId, mixed $id): Storage
    {
        if ($id === null || $id === '') {
            return CostingService::defaultStorage($siteId);
        }

        return Storage::where('id', (int) $id)->where('site_id', $siteId)->where('is_active', true)->first() ?? $this->fail('storage_id', 'Choose one of this site\'s active storages.');
    }

    private function mayGoNegative(User $u): bool
    {
        return Setting::get('negative_stock') === 'allow' && $u->allows('stock.negative');
    }

    /** Lock the balances involved and refuse when an outflow would take one below zero. @param array<int, float> $out item id => qty leaving */
    private function checkOut(User $u, Storage $st, array $out): void
    {
        if (! $out) {
            return;
        }
        $bal = StockBalance::where('storage_id', $st->id)->whereIn('stock_item_id', array_keys($out))->lockForUpdate()->get()->keyBy('stock_item_id');
        foreach ($out as $id => $q) {
            $have = (float) ($bal[$id]->qty ?? 0);
            if ($have - $q < -0.0005 && ! $this->mayGoNegative($u)) {
                $i = StockItem::find($id);
                throw new ApiError("Only {$have} {$i->unit} of {$i->name} in {$st->name}; that needs {$q}.", 'BELOW_ZERO', 422);
            }
        }
    }

    private function qty(mixed $v, string $field): float
    {
        if (! is_numeric($v) || (float) $v <= 0 || (float) $v > 1000000) {
            $this->fail($field, 'Enter a quantity (more than zero).');
        }

        return round((float) $v, 3);
    }

    /** @param array<string, mixed> $head */
    private function open(User $by, string $kind, int $siteId, Storage $st, array $head, ?string $idem, ?string $note): ProductionOrder
    {
        return ProductionOrder::create(['kind' => $kind, 'site_id' => $siteId, 'storage_id' => $st->id, 'status' => 'posted', 'idem' => $idem ?: null, 'note' => $note ? mb_substr(trim($note), 0, 255) : null, 'user_id' => $by->id] + $head);
    }

    private function line(ProductionOrder $o, string $dir, StockItem $i, float $qty, ?float $cost, ?float $share = null): ProductionLine
    {
        return ProductionLine::create(['production_order_id' => $o->id, 'direction' => $dir, 'stock_item_id' => $i->id, 'qty' => $qty, 'unit_cost_cents' => $cost, 'share_pct' => $share]);
    }

    private function existing(?string $idem): ?ProductionOrder
    {
        return $idem ? ProductionOrder::where('idem', $idem)->first() : null;
    }

    /** Make `$qtyMade` of a semi-finished item from its recipe in force today. */
    public function produce(User $by, int $siteId, mixed $storageId, StockItem $item, mixed $qtyMade, ?string $note = null, ?string $idem = null, mixed $sourceStorageId = null): ProductionOrder
    {
        $this->allow($by, $siteId);
        if ($dup = $this->existing($idem)) {
            return $dup;
        }
        $made = $this->qty($qtyMade, 'qty');
        $v = app(RecipeService::class)->versionOn('stock:'.$item->id);
        if (! $v || ! $v->yield_qty || $v->lines->isEmpty()) {
            throw new ApiError("{$item->name} has no production recipe yet.", 'NO_RECIPE', 422);
        }
        $st = $this->storage($siteId, $storageId);
        $src = ($sourceStorageId === null || $sourceStorageId === '') ? $st : $this->storage($siteId, $sourceStorageId);     // ingredients can come from another storage (the kitchen) than the one that receives the product (the commissary)
        foreach ([$src, $st] as $x) {
            $x->purpose === 'cost' || throw new ApiError($x->name.' is a revenue storage: production does not take from or put into it.', 'REVENUE_STORAGE', 422);
        }

        return DB::transaction(function () use ($by, $siteId, $st, $src, $item, $made, $note, $idem, $v) {
            $batches = $made / $v->yield_qty;
            $need = [];
            foreach ($v->lines as $l) {
                $need[$l->stock_item_id] = ($need[$l->stock_item_id] ?? 0) + round($l->qty * $batches, 3);
            }
            $this->checkOut($by, $src, $need);
            $o = $this->open($by, 'production', $siteId, $st, ['recipe_version_id' => $v->id], $idem, $note);
            $total = 0.0;
            $unknown = [];
            foreach ($need as $id => $q) {
                $ing = StockItem::findOrFail($id);
                $row = StockLedger::create(['site_id' => $siteId, 'storage_id' => $src->id, 'stock_item_id' => $id, 'qty' => -$q, 'type' => 'production_use', 'ref_type' => 'production', 'ref_id' => $o->id, 'user_id' => $by->id]);
                $c = $row->unit_cost_cents;
                $c === null && $unknown[] = $ing->name;
                $total += ($c ?? 0) * $q;
                $this->line($o, 'in', $ing, $q, $c === null ? null : (float) $c)->update(['storage_id' => $src->id]);
            }
            $unit = $total / $made;
            StockLedger::create(['site_id' => $siteId, 'storage_id' => $st->id, 'stock_item_id' => $item->id, 'qty' => $made, 'unit_cost_cents' => (int) round($unit), 'type' => 'production', 'ref_type' => 'production', 'ref_id' => $o->id, 'user_id' => $by->id]);
            $this->line($o, 'out', $item, $made, $unit);
            Audit::record('production.post', 'production_order', $o->id, null, ['kind' => 'production', 'item' => $item->code, 'qty' => $made, 'unit_cost_cents' => round($unit, 2), 'cost_unknown_for' => $unknown], $note, $siteId);

            return $o;
        });
    }

    /**
     * Cooking and apportion. `$out` is a list of ['stock_item_id', 'qty', 'share' (percent, apportion by shares)]. `$basis` for apportion: weight | share.
     *
     * @param  list<array<string, mixed>>  $out
     */
    public function convert(User $by, string $kind, int $siteId, mixed $storageId, StockItem $from, mixed $qtyIn, array $out, string $basis = 'weight', ?string $note = null, ?string $idem = null): ProductionOrder
    {
        $this->allow($by, $siteId);
        in_array($kind, ['cooking', 'apportion'], true) || $this->fail('kind', 'Choose cooking or apportion.');
        if ($dup = $this->existing($idem)) {
            return $dup;
        }
        $in = $this->qty($qtyIn, 'qty_in');
        $rows = [];
        foreach ($out as $n => $o) {
            if (($o['stock_item_id'] ?? '') === '' && ($o['qty'] ?? '') === '') {
                continue;   // an empty form row
            }
            $i = StockItem::find((int) ($o['stock_item_id'] ?? 0)) ?? $this->fail('out', 'Line '.($n + 1).': choose a stock item.');
            $i->id === $from->id && $this->fail('out', 'The result cannot be the item you start from.');
            $rows[$i->id] = ($rows[$i->id] ?? ['item' => $i, 'qty' => 0.0, 'share' => null]);
            $rows[$i->id]['qty'] += $this->qty($o['qty'] ?? null, 'out');
            isset($o['share']) && $o['share'] !== '' && $rows[$i->id]['share'] = (float) $o['share'];
        }
        if ($kind === 'cooking' && count($rows) !== 1) {
            $this->fail('out', 'Cooking turns one item into exactly one other.');
        }
        if ($kind === 'apportion' && count($rows) < 2) {
            $this->fail('out', 'Cutting gives at least two items.');
        }
        $shares = [];
        if ($kind === 'apportion' && $basis === 'share') {
            foreach ($rows as $id => $r) {
                if (($r['share'] ?? null) === null || $r['share'] <= 0) {
                    $this->fail('out', 'Give every result a cost share above zero.');
                }
                $shares[$id] = $r['share'];
            }
            abs(array_sum($shares) - 100) > 0.01 && $this->fail('out', 'The cost shares add up to '.round(array_sum($shares), 2).', not 100.');
        } else {
            $sum = array_sum(array_column($rows, 'qty'));
            foreach ($rows as $id => $r) {
                $shares[$id] = 100 * $r['qty'] / $sum;
            }
        }
        $st = $this->storage($siteId, $storageId);

        return DB::transaction(function () use ($by, $kind, $siteId, $st, $from, $in, $rows, $shares, $note, $idem) {
            $this->checkOut($by, $st, [$from->id => $in]);
            $o = $this->open($by, $kind, $siteId, $st, [], $idem, $note);
            $row = StockLedger::create(['site_id' => $siteId, 'storage_id' => $st->id, 'stock_item_id' => $from->id, 'qty' => -$in, 'type' => 'production_use', 'ref_type' => 'production', 'ref_id' => $o->id, 'user_id' => $by->id]);
            $total = ($row->unit_cost_cents ?? 0) * $in;
            $this->line($o, 'in', $from, $in, $row->unit_cost_cents === null ? null : (float) $row->unit_cost_cents);
            foreach ($rows as $id => $r) {
                $unit = $total * $shares[$id] / 100 / $r['qty'];
                StockLedger::create(['site_id' => $siteId, 'storage_id' => $st->id, 'stock_item_id' => $id, 'qty' => $r['qty'], 'unit_cost_cents' => (int) round($unit), 'type' => 'production', 'ref_type' => 'production', 'ref_id' => $o->id, 'user_id' => $by->id]);
                $this->line($o, 'out', $r['item'], $r['qty'], $unit, round($shares[$id], 3));
            }
            Audit::record('production.post', 'production_order', $o->id, null, ['kind' => $kind, 'from' => $from->code, 'qty_in' => $in, 'out' => collect($rows)->map(fn ($r) => $r['item']->code.' '.$r['qty'])->values()->all()], $note, $siteId);

            return $o;
        });
    }

    /** Take a posted document back: the product leaves, the ingredients return at the cost they went out at. */
    public function void(User $by, ProductionOrder $o, string $reason): ProductionOrder
    {
        $this->allow($by, $o->site_id);
        $reason = trim($reason);
        $reason === '' && $this->fail('reason', 'Give a reason.');

        return DB::transaction(function () use ($by, $o, $reason) {
            $o = ProductionOrder::lockForUpdate()->findOrFail($o->id);
            if ($o->status !== 'posted') {
                throw new ApiError('This document is already voided.', 'BAD_STATE', 409);
            }
            $st = Storage::findOrFail($o->storage_id);
            $lines = $o->lines;
            $out = [];                                                   // what must still be there to take back, per storage (a cut can go from one storage to another)
            foreach ($lines->where('direction', 'out') as $l) {
                $k = $l->storage_id ?: $st->id;
                $out[$k][$l->stock_item_id] = ($out[$k][$l->stock_item_id] ?? 0) + $l->qty;
            }
            foreach ($out as $storageId => $need) {
                $this->checkOut($by, Storage::findOrFail($storageId), $need);
            }
            foreach ($lines as $l) {
                $isOut = $l->direction === 'out';
                StockLedger::create(['site_id' => $o->site_id, 'storage_id' => $l->storage_id ?: $st->id, 'stock_item_id' => $l->stock_item_id, 'qty' => $isOut ? -$l->qty : $l->qty, 'unit_cost_cents' => $isOut ? null : ($l->unit_cost_cents === null ? null : (int) round($l->unit_cost_cents)),
                    'type' => 'production_void', 'ref_type' => 'production', 'ref_id' => $o->id, 'reason' => mb_substr($reason, 0, 255), 'user_id' => $by->id]);
            }
            $o->update(['status' => 'voided', 'voided_by' => $by->id, 'voided_at' => now(), 'void_reason' => mb_substr($reason, 0, 255)]);
            Audit::record('production.void', 'production_order', $o->id, ['status' => 'posted'], ['status' => 'voided'], $reason, $o->site_id);

            return $o;
        });
    }

    /** The recipe called for `$origQty` of one item; `$subQty` of another was used instead. The replacement leaves stock. */
    public function substitute(User $by, int $siteId, mixed $storageId, StockItem $original, StockItem $substitute, mixed $origQty, mixed $subQty, string $reason): StockSubstitution
    {
        $this->allow($by, $siteId);
        $original->id === $substitute->id && $this->fail('substitute_item_id', 'Choose a different item as the replacement.');
        $oq = $this->qty($origQty, 'original_qty');
        $sq = $this->qty($subQty, 'substitute_qty');
        $reason = trim($reason);
        $reason === '' && $this->fail('reason', 'Give a reason.');
        $st = $this->storage($siteId, $storageId);

        return DB::transaction(function () use ($by, $siteId, $st, $original, $substitute, $oq, $sq, $reason) {
            $this->checkOut($by, $st, [$substitute->id => $sq]);
            $row = StockLedger::create(['site_id' => $siteId, 'storage_id' => $st->id, 'stock_item_id' => $substitute->id, 'qty' => -$sq, 'type' => 'substitution', 'ref_type' => 'substitution', 'reason' => mb_substr($reason, 0, 255), 'user_id' => $by->id]);
            $s = StockSubstitution::create(['site_id' => $siteId, 'storage_id' => $st->id, 'original_item_id' => $original->id, 'substitute_item_id' => $substitute->id, 'original_qty' => $oq, 'substitute_qty' => $sq, 'reason' => mb_substr($reason, 0, 255), 'user_id' => $by->id]);
            $row->update(['ref_id' => $s->id]);
            Audit::record('stock.substitute', 'stock_item', $original->id, null, ['original' => $original->code, 'original_qty' => $oq, 'substitute' => $substitute->code, 'substitute_qty' => $sq], $reason, $siteId);

            return $s;
        });
    }

    /** Recent documents the user can see. */
    public function recent(User $u, ?int $siteId = null, int $limit = 60)
    {
        $ids = $u->siteIds();

        return ProductionOrder::with('lines')->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->when($siteId, fn ($q) => $q->where('site_id', $siteId))->orderByDesc('id')->limit($limit)->get();
    }
}
