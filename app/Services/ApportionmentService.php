<?php

namespace App\Services;

use App\Models\DisassemblyTemplate;
use App\Models\DisassemblyTemplateLine;
use App\Models\ProductionLine;
use App\Models\ProductionOrder;
use App\Models\ProductionWaste;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Storage;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cutting one item into several (a carcass into cuts, a fish into fillets) and sharing the cost of what went in across what came out.
 *  - The input can leave one storage (the kitchen) and the results go into another (the commissary): that is the issue to production, in one document.
 *  - The cost is shared by weight (quantity), by market value (quantity x value per unit) or by shares you give. Main results and by-products both carry cost;
 *    waste carries none, so the good results always add up to the whole input cost.
 *  - A template says what a cut is expected to give per unit, so each run shows its yield and how far every result is from what was expected.
 * Posts at once, as a production document of kind "apportion"; voiding it (ProductionService::void) puts everything back.
 */
class ApportionmentService
{
    public const BASES = ['weight' => 'By weight (quantity)', 'value' => 'By market value', 'share' => 'By the shares given'];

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

    private function num(mixed $v, string $field, bool $positive = true): float
    {
        if (! is_numeric($v) || (float) $v < 0 || ($positive && (float) $v == 0.0) || (float) $v > 1000000) {
            $this->fail($field, $positive ? 'Enter a quantity (more than zero).' : 'Enter a number (zero or more).');
        }

        return round((float) $v, 3);
    }

    // ------------------------------------------------------------ templates

    /** @param array<string, mixed> $in name, stock_item_id, basis, note, lines[] of kind, stock_item_id, label, expected, share, value */
    public function saveTemplate(User $by, ?DisassemblyTemplate $t, array $in): DisassemblyTemplate
    {
        $by->allows('stock.adjust') || throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        $name = trim((string) ($in['name'] ?? ''));
        $name !== '' || $this->fail('name', 'Name the cutting plan.');
        $from = StockItem::find((int) ($in['stock_item_id'] ?? 0)) ?? $this->fail('stock_item_id', 'Choose the item that is cut.');
        $basis = (string) ($in['basis'] ?? 'weight');
        isset(self::BASES[$basis]) || $this->fail('basis', 'Choose how the cost is shared.');
        $lines = [];
        foreach ((array) ($in['lines'] ?? []) as $n => $l) {
            if (($l['stock_item_id'] ?? '') === '' && ($l['label'] ?? '') === '' && ($l['expected'] ?? '') === '') {
                continue;
            }
            $kind = (string) ($l['kind'] ?? 'main');
            in_array($kind, ['main', 'byproduct', 'waste'], true) || $this->fail('lines', 'Line '.($n + 1).': choose main, by-product or waste.');
            $item = null;
            if ($kind === 'waste') {
                trim((string) ($l['label'] ?? '')) !== '' || $this->fail('lines', 'Line '.($n + 1).': name the waste (bones, trimmings).');
            } else {
                $item = StockItem::find((int) ($l['stock_item_id'] ?? 0)) ?? $this->fail('lines', 'Line '.($n + 1).': choose a stock item.');
                $item->id === $from->id && $this->fail('lines', 'A result cannot be the item that is cut.');
            }
            $share = ($l['share'] ?? '') === '' ? null : $this->num($l['share'], 'lines', false);
            $value = ($l['value'] ?? '') === '' ? null : (int) round($this->num($l['value'], 'lines', false) * 100);
            if ($basis === 'share' && $kind !== 'waste' && ! $share) {
                $this->fail('lines', 'Line '.($n + 1).': give a cost share.');
            }
            if ($basis === 'value' && $kind !== 'waste' && ! $value) {
                $this->fail('lines', 'Line '.($n + 1).': give a market value per unit.');
            }
            $lines[] = ['kind' => $kind, 'stock_item_id' => $item?->id, 'label' => $kind === 'waste' ? mb_substr(trim((string) $l['label']), 0, 80) : null, 'expected_per_unit' => $this->num($l['expected'] ?? null, 'lines'),
                'share_pct' => $kind === 'waste' ? null : $share, 'market_value_cents' => $kind === 'waste' ? null : $value];
        }
        count(array_filter($lines, fn ($l) => $l['kind'] !== 'waste')) >= 1 || $this->fail('lines', 'A cutting plan gives at least one result.');
        if ($basis === 'share' && abs(array_sum(array_column(array_filter($lines, fn ($l) => $l['kind'] !== 'waste'), 'share_pct')) - 100) > 0.01) {
            $this->fail('lines', 'The cost shares must add up to 100.');
        }

        return DB::transaction(function () use ($by, $t, $name, $from, $basis, $in, $lines) {
            $data = ['name' => mb_substr($name, 0, 80), 'stock_item_id' => $from->id, 'basis' => $basis, 'note' => trim((string) ($in['note'] ?? '')) ?: null];
            $t ? $t->update($data) : $t = DisassemblyTemplate::create($data + ['created_by' => $by->id]);
            $t->lines()->delete();
            foreach ($lines as $l) {
                DisassemblyTemplateLine::create($l + ['disassembly_template_id' => $t->id]);
            }
            Audit::record($t->wasRecentlyCreated ? 'disassembly_template.create' : 'disassembly_template.update', 'disassembly_template', $t->id, null, $data + ['lines' => count($lines)]);

            return $t;
        });
    }

    public function toggleTemplate(User $by, DisassemblyTemplate $t): DisassemblyTemplate
    {
        $by->allows('stock.adjust') || throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        $t->update(['is_active' => ! $t->is_active]);

        return $t;
    }

    // ------------------------------------------------------------ the run

    /**
     * Cut a template's item. `$actual` is template line id => what really came out (waste lines too); a blank result line counts as nothing.
     *
     * @param  array<int|string, mixed>  $actual
     */
    public function runTemplate(User $by, DisassemblyTemplate $t, int $siteId, mixed $outStorageId, mixed $sourceStorageId, mixed $qtyIn, array $actual, ?string $note = null, ?string $idem = null): ProductionOrder
    {
        $t->is_active || throw new ApiError('That cutting plan is switched off.', 'BAD_STATE', 409);
        $in = $this->num($qtyIn, 'qty_in');
        $outputs = [];
        $waste = [];
        foreach ($t->lines as $l) {
            $q = $actual[$l->id] ?? '';
            $expected = round($l->expected_per_unit * $in, 3);
            if ($l->kind === 'waste') {
                $waste[] = ['label' => $l->label, 'qty' => $q === '' ? 0.0 : $this->num($q, 'actual', false), 'expected' => $expected];
            } else {
                $outputs[] = ['stock_item_id' => $l->stock_item_id, 'kind' => $l->kind, 'qty' => $q === '' ? 0.0 : $this->num($q, 'actual', false), 'expected' => $expected, 'share' => $l->share_pct, 'value' => $l->market_value_cents];
            }
        }

        return $this->run($by, $siteId, $outStorageId, $sourceStorageId, StockItem::findOrFail($t->stock_item_id), $in, $outputs, $waste, $t->basis, $t->id, $note, $idem);
    }

    /**
     * @param  list<array<string, mixed>>  $outputs  stock_item_id, kind (main|byproduct), qty, expected, share (percent), value (cents per unit)
     * @param  list<array<string, mixed>>  $waste  label, qty, expected
     */
    public function run(User $by, int $siteId, mixed $outStorageId, mixed $sourceStorageId, StockItem $from, float $in, array $outputs, array $waste, string $basis, ?int $templateId = null, ?string $note = null, ?string $idem = null): ProductionOrder
    {
        $this->allow($by, $siteId);
        if ($idem && ($dup = ProductionOrder::where('idem', $idem)->first())) {
            return $dup;
        }
        isset(self::BASES[$basis]) || $this->fail('basis', 'Choose how the cost is shared.');
        $dest = $this->storage($siteId, $outStorageId, 'storage_id');
        $src = ($sourceStorageId === null || $sourceStorageId === '') ? $dest : $this->storage($siteId, $sourceStorageId, 'source_storage_id');
        foreach ([$src, $dest] as $s) {
            $s->purpose === 'cost' || throw new ApiError($s->name.' is a revenue storage: stock leaves and enters it by sale, requisition or transfer, not by cutting.', 'REVENUE_STORAGE', 422);
        }
        $rows = [];
        foreach ($outputs as $o) {
            $q = round((float) ($o['qty'] ?? 0), 3);
            if ($q <= 0) {
                continue;     // a result that gave nothing
            }
            $i = StockItem::find((int) ($o['stock_item_id'] ?? 0)) ?? $this->fail('out', 'Choose a stock item for every result.');
            $i->id === $from->id && $this->fail('out', 'A result cannot be the item you cut.');
            $k = $i->id;
            isset($rows[$k]) && $this->fail('out', $i->name.' is listed twice.');
            $rows[$k] = ['item' => $i, 'qty' => $q, 'kind' => ($o['kind'] ?? 'main') === 'byproduct' ? 'byproduct' : 'main', 'expected' => isset($o['expected']) ? (float) $o['expected'] : null, 'share' => isset($o['share']) && $o['share'] !== '' ? (float) $o['share'] : null,
                'value' => isset($o['value']) && $o['value'] !== '' ? (int) $o['value'] : ($i->estimated_cost_cents ? (int) $i->estimated_cost_cents : null)];
        }
        $rows || $this->fail('out', 'Enter what came out: at least one result.');
        $wastes = [];
        foreach ($waste as $w) {
            $q = round((float) ($w['qty'] ?? 0), 3);
            ($q > 0 || (float) ($w['expected'] ?? 0) > 0) && $wastes[] = ['label' => mb_substr(trim((string) ($w['label'] ?? 'Waste')), 0, 80) ?: 'Waste', 'qty' => $q, 'expected' => isset($w['expected']) ? (float) $w['expected'] : null];
        }
        // Weights only compare when everything is measured in the same unit.
        $units = collect($rows)->pluck('item.unit')->push($from->unit)->unique();
        if ($units->count() === 1) {
            $outTotal = array_sum(array_column($rows, 'qty')) + array_sum(array_column($wastes, 'qty'));
            $outTotal > $in * 1.005 + 0.0005 && $this->fail('out', 'The results and waste weigh '.round($outTotal, 3).', more than the '.round($in, 3).' that went in.');
        } elseif ($basis === 'weight') {
            $this->fail('basis', 'These items are not measured in the same unit, so cost cannot be shared by weight. Use market value or shares.');
        }
        $weights = [];
        switch ($basis) {
            case 'weight':
                foreach ($rows as $id => $r) {
                    $weights[$id] = $r['qty'];
                }
                break;
            case 'value':
                foreach ($rows as $id => $r) {
                    ($r['value'] ?? 0) > 0 || $this->fail('out', $r['item']->name.': give its market value per unit (or set an estimated cost on the item).');
                    $weights[$id] = $r['qty'] * $r['value'];
                }
                break;
            default:
                foreach ($rows as $id => $r) {
                    ($r['share'] ?? 0) > 0 || $this->fail('out', $r['item']->name.': give a cost share above zero.');
                    $weights[$id] = $r['share'];
                }
                abs(array_sum($weights) - 100) > 0.01 && $this->fail('out', 'The cost shares add up to '.round(array_sum($weights), 2).', not 100.');
        }
        $sum = array_sum($weights);

        return DB::transaction(function () use ($by, $siteId, $src, $dest, $from, $in, $rows, $wastes, $weights, $sum, $basis, $templateId, $note, $idem) {
            $this->checkOut($by, $src, [$from->id => $in]);
            $good = array_sum(array_column($rows, 'qty'));
            $sameUnit = collect($rows)->pluck('item.unit')->push($from->unit)->unique()->count() === 1;
            $o = ProductionOrder::create(['kind' => 'apportion', 'site_id' => $siteId, 'storage_id' => $dest->id, 'status' => 'posted', 'idem' => $idem ?: null, 'note' => $note ? mb_substr(trim($note), 0, 255) : null, 'user_id' => $by->id,
                'template_id' => $templateId, 'basis' => $basis, 'yield_pct' => $sameUnit ? round(100 * $good / $in, 2) : null]);
            $used = StockLedger::create(['site_id' => $siteId, 'storage_id' => $src->id, 'stock_item_id' => $from->id, 'qty' => -$in, 'type' => 'production_use', 'ref_type' => 'production', 'ref_id' => $o->id, 'user_id' => $by->id]);
            $total = ($used->unit_cost_cents ?? 0) * $in;
            ProductionLine::create(['production_order_id' => $o->id, 'direction' => 'in', 'stock_item_id' => $from->id, 'qty' => $in, 'unit_cost_cents' => $used->unit_cost_cents === null ? null : (float) $used->unit_cost_cents, 'storage_id' => $src->id]);
            $left = $total;
            $n = count($rows);
            $i = 0;
            foreach ($rows as $id => $r) {
                $i++;
                $alloc = $i === $n ? $left : round($total * $weights[$id] / $sum, 2);     // the last result takes the remainder, so the shares add up to the input cost exactly
                $left -= $alloc;
                $unit = $alloc / $r['qty'];
                StockLedger::create(['site_id' => $siteId, 'storage_id' => $dest->id, 'stock_item_id' => $id, 'qty' => $r['qty'], 'unit_cost_cents' => (int) round($unit), 'type' => 'production', 'ref_type' => 'production', 'ref_id' => $o->id, 'user_id' => $by->id]);
                ProductionLine::create(['production_order_id' => $o->id, 'direction' => 'out', 'stock_item_id' => $id, 'qty' => $r['qty'], 'unit_cost_cents' => $unit, 'share_pct' => $sum > 0 ? round(100 * $weights[$id] / $sum, 3) : null,
                    'storage_id' => $dest->id, 'kind' => $r['kind'], 'expected_qty' => $r['expected'], 'market_value_cents' => $r['value']]);
            }
            foreach ($wastes as $w) {
                ProductionWaste::create(['production_order_id' => $o->id, 'label' => $w['label'], 'qty' => $w['qty'], 'expected_qty' => $w['expected']]);
            }
            Audit::record('apportion.post', 'production_order', $o->id, null, ['from' => $from->code, 'qty_in' => $in, 'basis' => $basis, 'from_storage' => $src->code, 'to_storage' => $dest->code, 'yield_pct' => $o->yield_pct,
                'out' => collect($rows)->map(fn ($r) => $r['item']->code.' '.$r['qty'])->values()->all()], $note, $siteId);

            return $o;
        });
    }

    /** Yield and variance of a run: per result, actual against expected. @return array{yield: ?float, rows: list<array<string, mixed>>} */
    public function variance(ProductionOrder $o): array
    {
        $rows = [];
        foreach ($o->lines->where('direction', 'out') as $l) {
            $rows[] = ['item_id' => $l->stock_item_id, 'kind' => $l->kind, 'actual' => (float) $l->qty, 'expected' => $l->expected_qty, 'variance_pct' => $l->expected_qty ? round(100 * ($l->qty - $l->expected_qty) / $l->expected_qty, 1) : null];
        }
        foreach ($o->waste as $w) {
            $rows[] = ['item_id' => null, 'label' => $w->label, 'kind' => 'waste', 'actual' => (float) $w->qty, 'expected' => $w->expected_qty === null ? null : (float) $w->expected_qty, 'variance_pct' => $w->expected_qty ? round(100 * ($w->qty - $w->expected_qty) / $w->expected_qty, 1) : null];
        }

        return ['yield' => $o->yield_pct === null ? null : (float) $o->yield_pct, 'rows' => $rows];
    }

    private function storage(int $siteId, mixed $id, string $field): Storage
    {
        if ($id === null || $id === '') {
            return CostingService::defaultStorage($siteId);
        }

        return Storage::where('id', (int) $id)->where('site_id', $siteId)->where('is_active', true)->first() ?? $this->fail($field, 'Choose one of this site\'s active storages.');
    }

    private function checkOut(User $u, Storage $st, array $out): void
    {
        $bal = StockBalance::where('storage_id', $st->id)->whereIn('stock_item_id', array_keys($out))->lockForUpdate()->get()->keyBy('stock_item_id');
        foreach ($out as $id => $q) {
            $have = (float) ($bal[$id]->qty ?? 0);
            if ($have - $q < -0.0005 && ! (Setting::get('negative_stock') === 'allow' && $u->allows('stock.negative'))) {
                $i = StockItem::find($id);
                throw new ApiError("Only {$have} {$i->unit} of {$i->name} in {$st->name}; that needs {$q}.", 'BELOW_ZERO', 422);
            }
        }
    }
}
