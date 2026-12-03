<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\ConfigEntry;
use App\Models\ConfigPackage;
use App\Models\Sale;
use App\Models\Site;
use App\Services\OverviewService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $r)
    {
        $u = $r->user();
        $live = ConfigPackage::latestPublished(true);
        $sites = Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get();
        $today = Sale::visibleTo($u)->where('status', 'closed')->whereDate('business_date', now()->toDateString());

        $svc = app(OverviewService::class);
        $cur = $svc->currency($sites);
        $charts = $u->allows('sales.view') ? $this->charts($u, $sites) : null;
        $biz = ['stock' => $svc->stock($u, $sites), 'purchasing' => $svc->purchasing($u, $sites, $cur), 'finance' => $svc->finance($u, $sites, $cur)];
        $specs = $charts ? $this->salesSpecs($charts) : [];
        foreach ($biz as $b) {
            $specs = array_merge($specs, $b['charts'] ?? []);
        }

        return view('dashboard', [
            'biz' => $biz, 'specs' => $specs, 'cur' => $cur, 'salesSpecs' => $charts ? $this->salesSpecs($charts) : [],
            'sites' => $sites, 'live' => $live,
            'pending' => ConfigPackage::lite()->whereIn('status', ['draft', 'approved'])->orderByDesc('version')->get(),
            'drafts' => $u->allows('config.view') ? ConfigEntry::where('updated_at', '>', $live?->published_at ?? '1970-01-01')->count() : 0,
            'todayTotal' => (int) (clone $today)->sum('total_cents'), 'todayCount' => (clone $today)->count(),
            'recent' => $u->allows('audit.view') ? AuditEntry::with('actor')->latest('id')->limit(8)->get() : collect(),
            'charts' => $charts,
        ]);
    }

    /**
     * Figures for the charts. Money is shown in one currency (the one with the most sales in the period), because adding currencies together
     * would be wrong; sales in other currencies are counted in `other_currency_sales`.
     *
     * @return array<string, mixed>
     */
    private function charts($u, $sites): array
    {
        $days = 14;
        $from = now()->subDays($days - 1)->toDateString();
        $weekFrom = now()->subDays(6)->toDateString();
        $base = fn () => Sale::visibleTo($u)->where('sales.status', 'closed')->whereDate('sales.business_date', '>=', $from);
        $cur = (clone $base())->selectRaw('currency, sum(total_cents) t')->groupBy('currency')->orderByDesc('t')->value('currency');
        $scoped = fn () => $base()->when($cur, fn ($q) => $q->where('sales.currency', $cur));
        $other = $cur ? (clone $base())->where(fn ($q) => $q->where('sales.currency', '!=', $cur)->orWhereNull('sales.currency'))->count() : 0;

        $perDay = (clone $scoped())->selectRaw('business_date d, sum(total_cents) t, count(*) n')->groupBy('business_date')->get()->keyBy(fn ($r) => substr((string) $r->d, 0, 10));
        $labels = [];
        $values = [];
        $counts = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = Carbon::today()->subDays($i);
            $labels[] = $d->format('d M');
            $values[] = round(((int) ($perDay[$d->toDateString()]->t ?? 0)) / 100, 2);
            $counts[] = (int) ($perDay[$d->toDateString()]->n ?? 0);
        }
        $todayV = end($values);
        $yestV = $values[$days - 2] ?? 0;
        $week = array_sum(array_slice($values, -7));
        $prevWeek = array_sum(array_slice($values, 0, 7));

        $bySite = (clone $scoped())->whereDate('sales.business_date', '>=', $weekFrom)->join('sites', 'sites.id', '=', 'sales.site_id')
            ->selectRaw('sites.name n, sum(sales.total_cents) t')->groupBy('sites.name')->orderByDesc('t')->limit(8)->get();
        $tender = DB::table('sale_payments')->join('sales', fn ($j) => $j->on('sales.site_id', '=', 'sale_payments.site_id')->on('sales.pos_order_id', '=', 'sale_payments.pos_order_id'))
            ->where('sales.status', 'closed')->whereDate('sales.business_date', '>=', $weekFrom)->when($cur, fn ($q) => $q->where('sales.currency', $cur))
            ->when($u->siteIds() !== null, fn ($q) => $q->whereIn('sales.site_id', $u->siteIds()))
            ->selectRaw("coalesce(sale_payments.tender_label, sale_payments.method, 'Other') n, sum(sale_payments.amount_cents) t")->groupBy('n')->orderByDesc('t')->limit(6)->get();
        $items = DB::table('sale_lines')->joinSub((clone $scoped())->whereDate('sales.business_date', '>=', $weekFrom)->select('sales.id'), 's', 's.id', '=', 'sale_lines.sale_id')
            ->selectRaw('sale_lines.name n, sum(sale_lines.total_cents) t')->groupBy('sale_lines.name')->orderByDesc('t')->limit(8)->get();
        $cats = DB::table('sale_lines')->joinSub((clone $scoped())->whereDate('sales.business_date', '>=', $weekFrom)->select('sales.id'), 's', 's.id', '=', 'sale_lines.sale_id')
            ->selectRaw("coalesce(sale_lines.category, 'Uncategorised') n, sum(sale_lines.total_cents) t")->groupBy('n')->orderByDesc('t')->limit(6)->get();
        $todayN = (int) end($counts);
        $reporting = $sites->filter(fn ($s) => ! $s->isStale())->count();
        $m = fn ($rows) => ['labels' => $rows->pluck('n')->all(), 'values' => $rows->map(fn ($r) => round($r->t / 100, 2))->all()];

        return [
            'currency' => $cur, 'other_currency_sales' => $other,
            'today' => $todayV, 'yesterday' => $yestV, 'change_pct' => $yestV > 0 ? round(($todayV - $yestV) / $yestV * 100, 1) : null,
            'week' => round($week, 2), 'week_change_pct' => $prevWeek > 0 ? round(($week - $prevWeek) / $prevWeek * 100, 1) : null,
            'today_orders' => $todayN, 'average' => $todayN ? round($todayV / $todayN, 2) : 0,
            'sites_total' => $sites->count(), 'sites_reporting' => $reporting,
            'daily' => ['labels' => $labels, 'values' => $values, 'counts' => $counts],
            'by_site' => $m($bySite), 'by_tender' => $m($tender), 'top_items' => $m($items), 'by_category' => $m($cats),
        ];
    }

    /** The sales charts in the shape the overview page draws every chart from. @return list<array<string, mixed>> */
    private function salesSpecs(array $c): array
    {
        return [
            ['id' => 'cDaily', 'title' => 'Daily sales, last 14 days', 'type' => 'line', 'fmt' => 'money', 'labels' => $c['daily']['labels'], 'values' => $c['daily']['values'], 'tips' => $c['daily']['counts'], 'color' => '#072D59', 'wide' => true],
            ['id' => 'cTender', 'title' => 'How guests paid (7 days)', 'type' => 'doughnut', 'fmt' => 'money', 'labels' => $c['by_tender']['labels'], 'values' => $c['by_tender']['values']],
            ['id' => 'cSite', 'title' => 'By site (7 days)', 'type' => 'hbar', 'fmt' => 'money', 'labels' => $c['by_site']['labels'], 'values' => $c['by_site']['values'], 'color' => '#17634a'],
            ['id' => 'cItems', 'title' => 'Top items (7 days)', 'type' => 'hbar', 'fmt' => 'money', 'labels' => $c['top_items']['labels'], 'values' => $c['top_items']['values'], 'color' => '#FD6E88'],
            ['id' => 'cCats', 'title' => 'Categories (7 days)', 'type' => 'hbar', 'fmt' => 'money', 'labels' => $c['by_category']['labels'], 'values' => $c['by_category']['values'], 'color' => '#2A8FC4'],
        ];
    }
}
