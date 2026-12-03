<?php

namespace App\Services;

use App\Models\CostCorrection;
use App\Models\StockBalance;
use App\Models\StockLedger;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * Stock that left while the balance was empty or negative went out at a guess (or at no cost). Once a real cost exists, this finds those movements and
 * records what the cost of sales should have been: a correction row per movement, each only once. Stock and the ledger are not changed; the corrections
 * are the extra (or lower) cost to book, and the reports and accounts read them.
 */
class CostReconcileService
{
    private function allow(User $u): void
    {
        if (! $u->allows('purchasing.approve')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function pendingQuery(User $u, ?int $siteId)
    {
        $ids = $u->siteIds();

        return StockLedger::where('provisional', true)->whereNotIn('id', CostCorrection::select('ledger_id'))
            ->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->when($siteId && $u->canSeeSite($siteId), fn ($q) => $q->where('site_id', $siteId));
    }

    /** Movements waiting for a correction, and whether a real cost now exists for each. */
    public function pending(User $u, ?int $siteId = null): array
    {
        $out = [];
        foreach ($this->pendingQuery($u, $siteId)->orderBy('id')->limit(500)->get() as $row) {
            $b = StockBalance::where('storage_id', $row->storage_id)->where('stock_item_id', $row->stock_item_id)->first();
            $out[] = ['ledger' => $row, 'now' => $b && $b->avg_cost > 0 && $b->qty > 0 ? (float) $b->avg_cost : null];
        }

        return $out;
    }

    /** @return array{corrected: int, delta_cents: int, waiting: int} */
    public function run(User $by, ?int $siteId = null): array
    {
        $this->allow($by);

        return DB::transaction(function () use ($by, $siteId) {
            $n = 0;
            $sum = 0;
            $wait = 0;
            foreach ($this->pendingQuery($by, $siteId)->orderBy('id')->lockForUpdate()->get() as $row) {
                $b = StockBalance::where('storage_id', $row->storage_id)->where('stock_item_id', $row->stock_item_id)->first();
                if (! $b || $b->avg_cost <= 0 || $b->qty <= 0) {
                    $wait++;
                    continue;
                }
                $q = abs((float) $row->qty);
                $old = (float) ($row->unit_cost_cents ?? 0);
                $delta = (int) round(($b->avg_cost - $old) * $q);
                CostCorrection::create(['ledger_id' => $row->id, 'site_id' => $row->site_id, 'storage_id' => $row->storage_id, 'stock_item_id' => $row->stock_item_id, 'qty' => $q, 'old_cost_cents' => $old, 'new_cost_cents' => $b->avg_cost, 'delta_cents' => $delta, 'user_id' => $by->id]);
                $n++;
                $sum += $delta;
            }
            $n && Audit::record('cost.reconcile', 'stock_ledger', '*', null, ['corrected' => $n, 'delta_cents' => $sum], null, $siteId);

            return ['corrected' => $n, 'delta_cents' => $sum, 'waiting' => $wait];
        });
    }

    public function history(User $u, int $limit = 100)
    {
        $ids = $u->siteIds();

        return CostCorrection::when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->orderByDesc('id')->limit($limit)->get();
    }
}
