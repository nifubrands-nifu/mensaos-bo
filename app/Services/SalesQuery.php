<?php

namespace App\Services;

use App\Models\PosEvent;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Register filters and report queries. Everything goes through visibleTo(), so a user limited to some sites can never see (or export)
 * another site's sales.
 *
 * Report rules: business date = the sale's close time in its site's timezone; only closed sales count (voided are listed separately);
 * amounts are per currency and never added across currencies; money is integer minor units until display.
 */
class SalesQuery
{
    /** @param array<string, mixed> $f */
    public function filtered(User $u, array $f): Builder
    {
        $q = Sale::visibleTo($u);
        if (! empty($f['site_id'])) {
            $u->canSeeSite((int) $f['site_id']) ? $q->where('sales.site_id', (int) $f['site_id']) : $q->whereRaw('1 = 0');   // a site you may not see shows nothing
        }
        if (! empty($f['status']) && in_array($f['status'], ['closed', 'voided'], true)) {
            $q->where('sales.status', $f['status']);
        }
        if (! empty($f['order_type'])) {
            $q->where('sales.order_type', $f['order_type']);
        }
        if (! empty($f['from'])) {
            $q->whereDate('sales.business_date', '>=', $f['from']);
        }
        if (! empty($f['to'])) {
            $q->whereDate('sales.business_date', '<=', $f['to']);
        }
        if (! empty($f['q'])) {
            $t = trim((string) $f['q']);
            $q->where(fn ($w) => $w->where('sales.waiter', 'like', "%$t%")->orWhere('sales.table_label', 'like', "%$t%")->when(ctype_digit($t), fn ($x) => $x->orWhere('sales.pos_order_id', (int) $t)));
        }
        if (($f['unpaid'] ?? null) === '1') {
            $q->whereColumn('sales.paid_cents', '<', 'sales.total_cents');
        }

        return $q;
    }

    /** @return array<string, mixed> */
    public function reports(User $u, string $from, string $to, ?int $siteId): array
    {
        $base = fn () => Sale::visibleTo($u)->where('sales.status', 'closed')->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->when($siteId && $u->canSeeSite($siteId), fn ($q) => $q->where('sales.site_id', $siteId));

        $daily = $base()->selectRaw('business_date d, sales.site_id, currency, count(*) n, sum(total_cents) total, sum(discount_cents) disc, sum(fee_cents) fee, sum(tax_cents) tax, sum(refunded_cents) refunds')
            ->groupBy('business_date', 'sales.site_id', 'currency')->orderByDesc('d')->get();
        $byType = $base()->selectRaw('coalesce(order_type, \'—\') k, currency, count(*) n, sum(total_cents) total')->groupBy('order_type', 'currency')->orderByDesc('total')->get();
        $byCashier = $base()->selectRaw('coalesce(waiter, \'—\') k, currency, count(*) n, sum(total_cents) total')->groupBy('waiter', 'currency')->orderByDesc('total')->get();

        $tender = DB::table('sale_payments')->join('sales', fn ($j) => $j->on('sales.site_id', '=', 'sale_payments.site_id')->on('sales.pos_order_id', '=', 'sale_payments.pos_order_id'))
            ->whereIn('sales.id', $base()->select('sales.id'))
            ->selectRaw('coalesce(sale_payments.tender_label, sale_payments.method) k, sales.currency, count(*) n, sum(sale_payments.amount_cents) total, sum(sale_payments.refunded_cents) refunds')
            ->groupBy('k', 'sales.currency')->orderByDesc('total')->get();

        $voids = Sale::visibleTo($u)->where('sales.status', 'voided')->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->when($siteId && $u->canSeeSite($siteId), fn ($q) => $q->where('sales.site_id', $siteId))
            ->selectRaw('coalesce(void_reason, \'—\') k, count(*) n')->groupBy('void_reason')->orderByDesc('n')->get();

        $ids = $u->siteIds();
        $shifts = Shift::with([])->where('status', 'closed')->whereDate('closed_at', '>=', $from)->whereDate('closed_at', '<=', $to)
            ->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->when($siteId && $u->canSeeSite($siteId), fn ($q) => $q->where('site_id', $siteId))
            ->where('variance_cents', '!=', 0)->orderByDesc('closed_at')->limit(50)->get();

        $exceptions = PosEvent::whereIn('status', ['ignored', 'failed'])->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->where('received_at', '>=', now()->subDays(7))->count();

        return compact('daily', 'byType', 'byCashier', 'tender', 'voids', 'shifts', 'exceptions');
    }
}
