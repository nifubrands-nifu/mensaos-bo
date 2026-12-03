<?php

namespace App\Services;

use App\Models\GoodsReceipt;
use App\Models\LandedCost;
use App\Models\LandedCostLine;
use App\Models\StockLedger;
use App\Models\User;
use App\Services\Concerns\StockDocument;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * Extra costs of getting goods in (freight, duty, handling) spread over the lines of a goods receipt, by value or by quantity. The spread is added to the
 * value of the stock on hand as a revaluation (the ledger stays append-only), so it moves the average cost. Value that belongs to stock already used or sold
 * has nothing to attach to and is recorded as "not applied". A mistake is voided, which takes the same value back.
 */
class LandedCostService
{
    use StockDocument;

    public const BASES = ['amount' => 'By value of each line', 'quantity' => 'By quantity of each line'];

    public function add(User $by, GoodsReceipt $rc, string $label, mixed $amount, string $basis, ?string $note = null, bool $allowCredit = false): LandedCost
    {
        $this->allow($by, 'purchasing.manage', $rc->site_id);
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 80) {
            $this->fail('label', 'Name the cost (freight, duty...).');
        }
        if (! is_numeric($amount) || (float) $amount == 0.0 || (float) $amount > 1000000000 || ((float) $amount < 0 && ! $allowCredit)) {
            $this->fail('amount', 'Enter the amount (more than zero).');
        }
        isset(self::BASES[$basis]) || $this->fail('basis', 'Choose how to spread it.');
        $cents = (int) round((float) $amount * 100);

        return DB::transaction(function () use ($by, $rc, $label, $cents, $basis, $note) {
            $lines = DB::table('goods_receipt_lines')->where('goods_receipt_id', $rc->id)->get();
            $w = $lines->mapWithKeys(fn ($l) => [$l->id => $basis === 'amount' ? (float) $l->qty * $l->unit_cost_cents : (float) $l->qty]);
            if ($w->sum() <= 0) {
                $this->fail('basis', 'Nothing on this receipt has a value to spread by. Spread by quantity instead.');
            }
            $share = [];
            foreach ($w as $id => $x) {
                $share[$id] = (int) ($cents * $x / $w->sum());   // truncates towards zero: floor for a cost, the mirror for a credit
            }
            $share[$w->sortDesc()->keys()->first()] += $cents - array_sum($share);   // the odd cents go to the biggest line

            $lc = LandedCost::create(['goods_receipt_id' => $rc->id, 'label' => $label, 'amount_cents' => $cents, 'basis' => $basis, 'status' => 'posted', 'note' => $note ? mb_substr(trim($note), 0, 255) : null, 'user_id' => $by->id]);
            foreach ($lines as $l) {
                $delta = $share[$l->id];
                $sid = (int) StockLedger::where('ref_type', 'goods_receipt')->where('ref_id', $rc->id)->where('stock_item_id', $l->stock_item_id)->value('storage_id') ?: CostingService::defaultStorage($rc->site_id)->id;
                $applied = CostingService::qty($sid, $l->stock_item_id) > 0;
                LandedCostLine::create(['landed_cost_id' => $lc->id, 'stock_item_id' => $l->stock_item_id, 'storage_id' => $sid, 'delta_cents' => $delta, 'applied' => $applied]);
                $this->revalue($rc->site_id, $sid, $l->stock_item_id, $delta, $lc->id, $by, $applied);
            }
            Audit::record('landed_cost.add', 'goods_receipt', $rc->id, null, ['label' => $label, 'amount_cents' => $cents, 'basis' => $basis, 'not_applied' => $lc->lines()->where('applied', false)->count()], $note, $rc->site_id);

            return $lc;
        });
    }

    private function revalue(int $siteId, int $storageId, int $itemId, int $delta, int $lcId, User $by, bool $applied): void
    {
        if (! $applied || $delta === 0) {
            return;
        }
        StockLedger::create(['site_id' => $siteId, 'storage_id' => $storageId, 'stock_item_id' => $itemId, 'qty' => 0, 'unit_cost_cents' => 0, 'value_delta_cents' => $delta, 'type' => 'revaluation', 'ref_type' => 'landed_cost', 'ref_id' => $lcId,
            'reason' => 'Landed cost', 'user_id' => $by->id]);
    }

    public function void(User $by, LandedCost $lc, string $reason): LandedCost
    {
        $rc = GoodsReceipt::findOrFail($lc->goods_receipt_id);
        $this->allow($by, 'purchasing.manage', $rc->site_id);
        $reason = $this->needReason($reason);

        return DB::transaction(function () use ($by, $lc, $rc, $reason) {
            $lc = LandedCost::lockForUpdate()->findOrFail($lc->id);
            if ($lc->status !== 'posted') {
                throw new ApiError('This cost is already voided.', 'BAD_STATE', 409);
            }
            foreach ($lc->lines as $l) {
                $l->applied && $this->revalue($rc->site_id, $l->storage_id, $l->stock_item_id, -$l->delta_cents, $lc->id, $by, true);
            }
            $lc->update(['status' => 'voided', 'voided_by' => $by->id, 'void_reason' => $reason]);
            Audit::record('landed_cost.void', 'goods_receipt', $rc->id, ['status' => 'posted'], ['status' => 'voided', 'label' => $lc->label], $reason, $rc->site_id);

            return $lc;
        });
    }
}
