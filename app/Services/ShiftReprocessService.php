<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\SaleReprocessing;
use App\Models\Shift;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * Moves closed sales (with their payments) to another till shift of the same site, for when a sale was rung under the wrong cashier or shift.
 * Nothing about the money changes. A preview shows what each shift gains or loses first; applying needs `sales.reprocess` and a reason, is
 * logged per sale and in the audit log, and is idempotent: the same request key cannot move a sale twice.
 */
class ShiftReprocessService
{
    public const MAX = 200;

    /** @return list<array<string, mixed>> */
    public function search(User $u, int $siteId, array $f): array
    {
        $this->site($u, $siteId);
        $q = Sale::where('site_id', $siteId)->where('status', 'closed')->orderByDesc('closed_at')->limit(self::MAX);
        if (! empty($f['shift'])) {
            $q->where('pos_shift_id', (int) $f['shift']);
        }
        if (! empty($f['from'])) {
            $q->whereDate('business_date', '>=', $f['from']);
        }
        if (! empty($f['to'])) {
            $q->whereDate('business_date', '<=', $f['to']);
        }
        if (! empty($f['order']) && ctype_digit((string) $f['order'])) {
            $q->where('pos_order_id', (int) $f['order']);
        }
        if (! empty($f['waiter'])) {
            $q->where('waiter', 'like', '%'.$f['waiter'].'%');
        }
        $moved = SaleReprocessing::where('site_id', $siteId)->pluck('pos_order_id')->flip();

        return $q->get()->map(fn (Sale $s) => ['id' => $s->id, 'order' => $s->pos_order_id, 'closed_at' => $s->closed_at?->format('Y-m-d H:i'), 'waiter' => $s->waiter, 'shift' => $s->pos_shift_id,
            'total_cents' => (int) $s->total_cents, 'moved' => isset($moved[$s->pos_order_id])])->all();
    }

    /** Shifts of a site, for the pick lists. */
    public function shifts(User $u, int $siteId): array
    {
        $this->site($u, $siteId);

        return Shift::where('site_id', $siteId)->orderByDesc('opened_at')->limit(200)->get()->map(fn ($s) => ['id' => $s->pos_shift_id, 'label' => '#'.$s->pos_shift_id.' · '.($s->cashier ?: '—').' · '.$s->opened_at?->format('Y-m-d H:i').' · '.$s->status])->all();
    }

    /**
     * What would change, per shift, without changing it.
     *
     * @param  list<int>  $saleIds
     * @return array{sales: int, skipped: list<string>, shifts: list<array<string, mixed>>, closed_target: bool}
     */
    public function preview(User $u, int $siteId, array $saleIds, int $toShift): array
    {
        [$sales, $skipped, $target] = $this->resolve($u, $siteId, $saleIds, $toShift);
        $shifts = [];
        $bump = function (?int $shift, string $field, int $by) use (&$shifts) {
            $k = (string) $shift;
            $shifts[$k] ??= ['shift' => $shift, 'sales' => 0, 'sales_cents' => 0, 'cash_cents' => 0, 'other_cents' => 0];
            $shifts[$k][$field] += $by;
        };
        foreach ($sales as $s) {
            $pay = DB::table('sale_payments')->where('site_id', $siteId)->where('pos_order_id', $s->pos_order_id)->get();
            foreach ([[$s->pos_shift_id, -1], [$toShift, 1]] as [$sh, $sign]) {
                $bump($sh, 'sales', $sign);
                $bump($sh, 'sales_cents', $sign * (int) $s->total_cents);
                $bump($sh, 'cash_cents', $sign * (int) $pay->where('method', 'cash')->sum('amount_cents'));
                $bump($sh, 'other_cents', $sign * (int) $pay->where('method', '!=', 'cash')->sum('amount_cents'));
            }
        }

        return ['sales' => count($sales), 'skipped' => $skipped, 'shifts' => array_values($shifts), 'closed_target' => $target->status === 'closed'];
    }

    /** @param list<int> $saleIds @return array{moved: int, skipped: list<string>} */
    public function apply(User $u, int $siteId, array $saleIds, int $toShift, string $reason, string $batchKey): array
    {
        if (! $u->allows('sales.reprocess')) {
            throw new ApiError('You may not reprocess sales.', 'FORBIDDEN', 403);
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new ApiError('Give a reason (at least a few words).', 'REASON_REQUIRED', 422);
        }
        if ($batchKey === '' || strlen($batchKey) > 64) {
            throw new ApiError('Missing request key.', 'BAD_REQUEST', 422);
        }

        return DB::transaction(function () use ($u, $siteId, $saleIds, $toShift, $reason, $batchKey) {
            [$sales, $skipped] = $this->resolve($u, $siteId, $saleIds, $toShift, true);
            $moved = 0;
            $before = [];
            foreach ($sales as $s) {
                if (SaleReprocessing::where('batch_key', $batchKey)->where('pos_order_id', $s->pos_order_id)->exists()) {
                    $skipped[] = "#{$s->pos_order_id}: already done by this request.";
                    continue;
                }
                $from = $s->pos_shift_id;
                SaleReprocessing::create(['site_id' => $siteId, 'pos_order_id' => $s->pos_order_id, 'from_shift_id' => $from, 'to_shift_id' => $toShift, 'batch_key' => $batchKey, 'reason' => mb_substr($reason, 0, 255), 'user_id' => $u->id]);
                $s->update(['pos_shift_id' => $toShift]);
                DB::table('sale_payments')->where('site_id', $siteId)->where('pos_order_id', $s->pos_order_id)->update(['pos_shift_id' => $toShift]);
                $before[$s->pos_order_id] = $from;
                $moved++;
            }
            if ($moved) {
                Audit::record('sales.reprocessed', 'site', Site::find($siteId)?->code, ['from_shift' => $before], ['to_shift' => $toShift, 'sales' => $moved, 'batch' => $batchKey], $reason, $siteId);
            }

            return ['moved' => $moved, 'skipped' => $skipped];
        });
    }

    /** The shift a sale counts in once corrected: the Ingestor keeps it when later POS events repeat the old one. */
    public static function shiftFor(int $siteId, int $orderId, ?int $incoming): ?int
    {
        $to = SaleReprocessing::where('site_id', $siteId)->where('pos_order_id', $orderId)->latest('id')->value('to_shift_id');

        return $to !== null ? (int) $to : $incoming;
    }

    private function site(User $u, int $siteId): Site
    {
        if (! $u->canSeeSite($siteId)) {
            throw new ApiError('You cannot see that site.', 'FORBIDDEN', 403);
        }

        return Site::findOrFail($siteId);
    }

    /** @return array{0: \Illuminate\Support\Collection, 1: list<string>, 2: Shift} */
    private function resolve(User $u, int $siteId, array $saleIds, int $toShift, bool $lock = false): array
    {
        $this->site($u, $siteId);
        $saleIds = array_values(array_unique(array_map('intval', $saleIds)));
        if (! $saleIds) {
            throw new ApiError('Choose at least one sale.', 'NOTHING_CHOSEN', 422);
        }
        if (count($saleIds) > self::MAX) {
            throw new ApiError('At most '.self::MAX.' sales at a time.', 'TOO_MANY', 422);
        }
        $target = Shift::where('site_id', $siteId)->where('pos_shift_id', $toShift)->first() ?? throw new ApiError('That shift does not exist at this site.', 'NO_SUCH_SHIFT', 422);
        $q = Sale::where('site_id', $siteId)->whereIn('id', $saleIds);
        $found = ($lock ? $q->lockForUpdate() : $q)->get();
        $skipped = [];
        $ok = $found->filter(function (Sale $s) use ($toShift, &$skipped) {
            if ($s->status !== 'closed') {
                $skipped[] = "#{$s->pos_order_id}: only closed sales can be moved.";

                return false;
            }
            if ((int) $s->pos_shift_id === $toShift) {
                $skipped[] = "#{$s->pos_order_id}: already in that shift.";

                return false;
            }

            return true;
        })->values();
        foreach (array_diff($saleIds, $found->pluck('id')->all()) as $missing) {
            $skipped[] = "Sale $missing was not found at this site.";
        }

        return [$ok, $skipped, $target];
    }
}
