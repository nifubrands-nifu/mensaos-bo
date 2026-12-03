<?php

namespace App\Http\Controllers;

use App\Models\CashMovement;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\Site;
use App\Services\Audit;
use App\Services\SalesQuery;
use Illuminate\Http\Request;

class SalesController extends Controller
{
    public function __construct(private readonly SalesQuery $q) {}

    public function register(Request $r)
    {
        $u = $r->user();
        $q = $this->q->filtered($u, $r->query());
        $totals = (clone $q)->selectRaw('count(*) c, coalesce(sum(total_cents),0) t, coalesce(sum(paid_cents),0) p, coalesce(sum(refunded_cents),0) rf, coalesce(sum(tax_cents),0) tx')->first();

        return view('sales.register', ['totals' => $totals,
            'sites' => Site::visibleTo($u)->orderBy('name')->get(), 'f' => $r->query(), 'orderTypes' => Sale::visibleTo($u)->distinct()->pluck('order_type')->filter()->values()]);
    }

    /** Rows for the register's DataTable (server side: sorting, search and paging happen in the database). */
    public function data(Request $r)
    {
        $u = $r->user();
        $q = $this->q->filtered($u, $r->query());
        $total = Sale::visibleTo($u)->count();
        $term = trim((string) (($r->query('search')['value'] ?? '')));
        if ($term !== '') {
            $q->where(fn ($w) => $w->where('sales.waiter', 'like', "%$term%")->orWhere('sales.table_label', 'like', "%$term%")->orWhere('sales.order_type', 'like', "%$term%")
                ->when(ctype_digit($term), fn ($x) => $x->orWhere('sales.pos_order_id', (int) $term)));
        }
        $filtered = (clone $q)->count();
        $cols = ['sales.site_id', 'sales.pos_order_id', 'sales.closed_at', 'sales.order_type', 'sales.waiter', 'sales.table_label', 'sales.total_cents', 'sales.paid_cents', 'sales.refunded_cents', 'sales.status'];
        $o = $r->query('order')[0] ?? [];
        $col = $cols[(int) ($o['column'] ?? 2)] ?? 'sales.closed_at';
        $dir = ($o['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $length = (int) $r->query('length', 25);
        $length = $length < 0 ? 500 : max(1, min($length, 500));
        $m = fn ($c) => number_format($c / 100, 2);
        $rows = $q->with('site:id,code')->orderBy($col, $dir)->orderByDesc('sales.id')->skip(max(0, (int) $r->query('start', 0)))->take($length)->get()->map(fn ($s) => [
            'site' => $s->site->code, 'order' => '#'.$s->pos_order_id, 'url' => route('sales.show', $s), 'closed' => $s->closed_at?->format('Y-m-d H:i'), 'type' => $s->order_type, 'waiter' => $s->waiter, 'table' => $s->table_label,
            'total' => $m($s->total_cents), 'paid' => $m($s->paid_cents), 'refunded' => $m($s->refunded_cents),
            'status' => $s->status === 'voided' ? ['label' => 'voided', 'class' => 'bad'] : ($s->paid_cents < $s->total_cents ? ['label' => 'balance '.$m($s->total_cents - $s->paid_cents), 'class' => 'warn'] : ['label' => 'paid', 'class' => 'ok']),
        ])->all();

        return response()->json(['draw' => (int) $r->query('draw'), 'recordsTotal' => $total, 'recordsFiltered' => $filtered, 'data' => $rows]);
    }

    public function show(Request $r, Sale $sale)
    {
        abort_unless($r->user()->canSeeSite($sale->site_id), 404);

        return view('sales.show', ['sale' => $sale->load('site'), 'payments' => $sale->payments()->get()]);
    }

    public function export(Request $r)
    {
        $u = $r->user();
        $rows = $this->q->filtered($u, $r->query())->with('site:id,code')->orderByDesc('closed_at')->limit(50000)->get();
        Audit::record('sales.exported', 'sales', null, null, ['rows' => $rows->count(), 'filters' => $r->query()]);

        return response()->streamDownload(function () use ($rows) {
            $o = fopen('php://output', 'w');
            fputcsv($o, ['site', 'order', 'status', 'type', 'closed_at', 'business_date', 'waiter', 'table', 'currency', 'subtotal', 'discount', 'fee', 'tax', 'total', 'paid', 'refunded', 'config_version']);
            foreach ($rows as $s) {
                $m = fn ($c) => number_format($c / 100, 2, '.', '');
                fputcsv($o, [$s->site->code, $s->pos_order_id, $s->status, $s->order_type, $s->closed_at?->toIso8601String(), $s->business_date?->toDateString(), $s->waiter, $s->table_label, $s->currency,
                    $m($s->subtotal_cents), $m($s->discount_cents), $m($s->fee_cents), $m($s->tax_cents), $m($s->total_cents), $m($s->paid_cents), $m($s->refunded_cents), $s->config_version]);
            }
            fclose($o);
        }, 'sales-register-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    public function reports(Request $r)
    {
        $u = $r->user();
        $from = $r->query('from', now()->subDays(6)->toDateString());
        $to = $r->query('to', now()->toDateString());
        $siteId = $r->query('site_id');

        return view('sales.reports', ['from' => $from, 'to' => $to, 'siteId' => $siteId, 'sites' => Site::visibleTo($u)->orderBy('name')->get()] + $this->q->reports($u, $from, $to, $siteId ? (int) $siteId : null));
    }
}
