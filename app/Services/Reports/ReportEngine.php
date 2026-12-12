<?php

namespace App\Services\Reports;

use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The back-office reports. They answer from what the tills have synced (sales, lines, payments, refunds, shifts,
 * cash movements, house accounts, attendance), across the sites the person may see, in one currency at a time.
 *
 * Every report returns the same shape the POS reports use: empty, kpis, charts, tables, notes.
 * Amounts leave here in major units (cents / 100); the page and the exports format them.
 */
final class ReportEngine
{
    use VoidAndAccountReports;

    /** @return array<string, array{0: string, 1: string, 2: string, 3: list<array<string, mixed>>}> key => group, title, blurb, options */
    public static function catalog(): array
    {
        $by = ['name' => 'by', 'label' => 'Group by', 'choices' => ['item' => 'Item', 'category' => 'Category', 'size' => 'Size'], 'default' => 'item'];

        return [
            'overview' => ['overview', 'Analytics dashboard', 'How the period went against the one before: revenue, trend, busiest hours, payment mix, top items, sites.', []],
            'daily_summary' => ['revenue', 'Daily summary', 'One line per day: orders, guests, sales, tax, discounts, refunds and net.', []],
            'revenue_by_type' => ['revenue', 'Revenue by payment type', 'What came in by cash, card, mobile money and so on, with refunds taken off.', []],
            'revenue_per_hour' => ['revenue', 'Revenue per hour', 'Net sales for every hour of the day, so rushes and quiet times show.', []],
            'revenue_by_weekday' => ['revenue', 'Revenue by weekday', 'Which days of the week earn the most, with a weekday-by-hour heat table.', []],
            'revenue_by_site' => ['revenue', 'Revenue by site', 'Every site side by side, with the daily trend of each.', []],
            'revenue_by_waiter' => ['revenue', 'Revenue by waiter', 'What each waiter sold, their average bill and guests served.', []],
            'order_types' => ['revenue', 'Order types', 'Dine-in, take-out, delivery and the rest: orders, guests and revenue.', []],
            'orders_by_payment' => ['revenue', 'Orders by payment type', 'Each paid order with how it was settled.', []],
            'tips' => ['revenue', 'Tips and contributions', 'Tips and charitable contributions by payment type and waiter. They are not part of sales.', []],
            'item_sales' => ['items', 'Item sales', 'What sold, by item, category or size, with the share of revenue.', [$by]],
            'written_off' => ['items', 'Written-off items', 'Food and drink removed with a write-off, or given away without revenue, by reason and who bears the cost.', []],
            'consumption' => ['items', 'Item consumption', 'Sales and write-offs together: everything that left the kitchen and bar.', [$by]],
            'discounts' => ['control', 'Discounts and surcharges', 'Orders with a discount or a surcharge, by waiter and by day.', []],
            'z_reports' => ['control', 'Z reports', 'Every Z report: each till\'s own report when it closed, and the whole shift report when the main till closed the shift. Cash expected, counted and the difference.', []],
            'void_register' => ['control', 'Void register', 'Every void: what was voided, who voided and who posted it, the times, the reason, and whether stock was written off and what it cost.', []],
            'sensitive' => ['control', 'Voids and refunds', 'Voided orders and refunds issued, who sold them and why.', []],
            'shift_totals' => ['cash', 'Shifts and cash variance', 'Every closed till shift with expected, counted and the difference.', []],
            'cash_movements' => ['cash', 'Cash movements', 'Cash put in and taken out of the drawer, with the reasons.', []],
            'staff_accounts' => ['people', 'House and staff accounts', 'Bills charged to house or staff accounts and the repayments.', []],
            'account_registry' => ['cash', 'Account registry', 'Every posted receipt, one line each.', []],
            'staff_to_pay' => ['people', 'Staff to pay', 'What each employee owes: opening balance, charged, repaid and closing, with every entry and the costs put on them by write-offs.', []],
            'complimentary_detail' => ['people', 'Complimentary accounts', 'Complimentary accounts with opening, charged, repaid and closing, and the items given away.', []],
            'house_accounts_detail' => ['people', 'House accounts', 'House and other accounts with opening, charged, repaid and closing, every entry with its running balance.', []],
            'staff_meals' => ['people', 'Staff meals', 'Free employee meals: write-offs where the cost was put on an employee.', []],
            'chef_production' => ['people', 'Chef production', 'What each chef prepared, how fast, and when.', []],
            'cash_roll' => ['cash', 'Fiscal receipts', 'The fiscal (tax authority) receipts sent for these sales and the ones still waiting or failed.', []],
            'attendance' => ['people', 'Employee attendance', 'Hours worked per person and per day from the till clock.', []],
        ];
    }

    /** Reports that stay on the till only. None now: tips, write-offs, staff meals, chef production and fiscal receipts are synced. */
    public const POS_ONLY = [];

    public static function groups(): array
    {
        return ['overview' => 'Overview', 'revenue' => 'Revenue', 'items' => 'Items', 'cash' => 'Cash and shifts', 'people' => 'People', 'control' => 'Control'];
    }

    /** @return array<string, mixed> */
    public function build(string $key, ReportFilters $f): array
    {
        $cat = self::catalog()[$key] ?? null;
        abort_unless($cat, 404);
        $chosen = [];
        foreach ($cat[3] as $o) {
            $v = $f->opt[$o['name']] ?? $o['default'];
            $chosen[$o['name']] = isset($o['choices'][$v]) ? $v : $o['default'];
        }
        $r = $this->{'r_'.$key}($f, $chosen);
        $r += ['empty' => false, 'kpis' => [], 'charts' => [], 'tables' => [], 'notes' => []];
        $r['empty'] = $r['empty'] || ($f->siteIds === [] ? true : $this->nothing($f));

        return ['key' => $key, 'title' => $cat[1], 'blurb' => $cat[2], 'group' => $cat[0], 'options' => $cat[3], 'chosen' => $chosen, 'currency' => $f->currency,
            'scope' => ['from' => $f->from, 'to' => $f->to, 'sites' => $this->siteNames($f), 'label' => $this->label($f)], 'generated_at' => now()->toIso8601String()] + $r;
    }

    private function nothing(ReportFilters $f): bool
    {
        $r = [$f->from.' 00:00:00', $f->to.' 23:59:59'];

        return ! $this->sales($f)->exists() && ! DB::table('pos_voids')->whereIn('site_id', $f->siteIds)->whereBetween('business_date', [$f->from, $f->to])->exists() && ! DB::table('house_entries')->whereIn('site_id', $f->siteIds)->whereBetween('occurred_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])->exists() && ! DB::table('tips')->whereIn('site_id', $f->siteIds)->whereBetween('occurred_at', $r)->exists() && ! DB::table('pos_write_offs')->whereIn('site_id', $f->siteIds)->whereBetween('business_date', [$f->from, $f->to])->exists()
            && ! DB::table('chef_productions')->whereIn('site_id', $f->siteIds)->whereBetween('business_date', [$f->from, $f->to])->exists() && ! DB::table('fiscal_receipts')->whereIn('site_id', $f->siteIds)->whereBetween('business_date', [$f->from, $f->to])->exists() && ! DB::table('shifts')->whereIn('site_id', $f->siteIds)->whereBetween('opened_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])->exists()
            && ! DB::table('attendance_records')->whereIn('site_id', $f->siteIds)->whereBetween('clock_in_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])->exists();
    }

    private function siteNames(ReportFilters $f): string
    {
        $n = Site::whereIn('id', $f->siteIds)->orderBy('name')->pluck('name');

        return $n->count() > 3 ? $n->take(3)->implode(', ').' +'.($n->count() - 3) : $n->implode(', ');
    }

    private function label(ReportFilters $f): string
    {
        return ($f->from === $f->to ? $f->from : $f->from.' to '.$f->to).' · '.$this->siteNames($f).' · '.$f->currency;
    }

    // ---------------------------------------------------------------- helpers

    private static function m(int|float $cents): float
    {
        return round($cents / 100, 2);
    }

    private static function kpi(string $label, int|float|string $value, string $kind = 'money', ?string $hint = null, ?string $tone = null, ?float $delta = null): array
    {
        return ['label' => $label, 'value' => $value, 'kind' => $kind, 'hint' => $hint, 'tone' => $tone, 'delta' => $delta];
    }

    private static function table(string $title, array $cols, array $rows, ?array $totals = null, ?string $note = null): array
    {
        return ['title' => $title, 'columns' => array_map(fn ($c) => ['key' => $c[0], 'label' => $c[1], 'type' => $c[2] ?? 'text'], $cols), 'rows' => array_values($rows), 'totals' => $totals, 'note' => $note];
    }

    private static function chart(string $id, string $type, string $title, array $labels, array $series, array $opt = []): array
    {
        return ['id' => $id, 'type' => $type, 'title' => $title, 'labels' => array_values($labels), 'series' => $series] + $opt + ['money' => true, 'stacked' => false];
    }

    /** Change from the earlier period, in percent; null when there is nothing to compare with. */
    private static function delta(int|float $now, int|float $before): ?float
    {
        return $before > 0 ? round(($now - $before) / $before * 100, 1) : null;
    }

    private static function pct(int|float $part, int|float $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
    }

    /** Closed sales of the period, one currency, the sites the person may see. */
    private function sales(ReportFilters $f, bool $voided = false)
    {
        return DB::table('sales')->whereIn('sales.site_id', $f->siteIds)->where('sales.status', $voided ? 'voided' : 'closed')->where('sales.currency', $f->currency)
            ->whereBetween('sales.business_date', [$f->from, $f->to]);
    }

    /** @return array<int, string> site id => timezone */
    private function zones(ReportFilters $f): array
    {
        return Site::whereIn('id', $f->siteIds)->pluck('timezone', 'id')->map(fn ($z) => $z ?: 'UTC')->all();
    }

    private function local(?string $utc, string $tz): ?Carbon
    {
        return $utc ? Carbon::parse($utc, 'UTC')->setTimezone($tz) : null;
    }

    /** @return array{orders: int, guests: int, total: int, tax: int, discount: int, fee: int, refunded: int, voids: int} */
    private function totals(ReportFilters $f): array
    {
        $s = $this->sales($f)->selectRaw('count(*) orders, coalesce(sum(guests),0) guests, coalesce(sum(total_cents),0) total, coalesce(sum(tax_cents),0) tax, coalesce(sum(discount_cents),0) discount, coalesce(sum(fee_cents),0) fee, coalesce(sum(refunded_cents),0) refunded')->first();

        return ['orders' => (int) $s->orders, 'guests' => (int) $s->guests, 'total' => (int) $s->total, 'tax' => (int) $s->tax, 'discount' => (int) $s->discount, 'fee' => (int) $s->fee, 'refunded' => (int) $s->refunded,
            'voids' => (int) $this->sales($f, true)->count()];
    }

    /** @return list<string> every date from..to */
    private function dates(ReportFilters $f): array
    {
        $out = [];
        for ($d = Carbon::parse($f->from); $d->toDateString() <= $f->to; $d->addDay()) {
            $out[] = $d->toDateString();
        }

        return $out;
    }

    /** @return array<string, int> date => net cents */
    private function dailyNet(ReportFilters $f): array
    {
        return $this->sales($f)->selectRaw('business_date d, sum(total_cents - refunded_cents) n')->groupBy('d')->pluck('n', 'd')->map(fn ($v) => (int) $v)->all();
    }

    /** @return array<int, array{net: int, orders: int, guests: int}> hour 0-23, in each site's own time */
    private function hours(ReportFilters $f): array
    {
        $z = $this->zones($f);
        $h = array_fill(0, 24, ['net' => 0, 'orders' => 0, 'guests' => 0]);
        foreach ($this->sales($f)->select('site_id', 'closed_at', 'total_cents', 'refunded_cents', 'guests')->orderBy('sales.id')->cursor() as $s) {
            $t = $this->local($s->closed_at, $z[$s->site_id] ?? 'UTC');
            if ($t) {
                $h[$t->hour]['net'] += (int) $s->total_cents - (int) $s->refunded_cents;
                $h[$t->hour]['orders']++;
                $h[$t->hour]['guests'] += (int) $s->guests;
            }
        }

        return $h;
    }

    /** @return Collection<int, object> payments of the period's closed sales, with the method grouped */
    private function payments(ReportFilters $f): Collection
    {
        return DB::table('sale_payments as p')->join('sales', fn ($j) => $j->on('sales.site_id', '=', 'p.site_id')->on('sales.pos_order_id', '=', 'p.pos_order_id'))
            ->whereIn('p.site_id', $f->siteIds)->where('sales.status', 'closed')->where('sales.currency', $f->currency)->whereBetween('sales.business_date', [$f->from, $f->to])
            ->selectRaw("coalesce(nullif(p.tender_label,''), p.method, 'Other') as tender, p.method, p.amount_cents, p.refunded_cents, sales.business_date, p.site_id, p.pos_order_id")->get();
    }

    private static function typeName(?string $t): string
    {
        return $t ? ucfirst(str_replace(['_', '-'], ' ', $t)) : 'Unspecified';
    }

    /** @return Collection<int, object> */
    private function lines(ReportFilters $f)
    {
        return DB::table('sale_lines as l')->join('sales', 'sales.id', '=', 'l.sale_id')->whereIn('sales.site_id', $f->siteIds)->where('sales.status', 'closed')
            ->where('sales.currency', $f->currency)->whereBetween('sales.business_date', [$f->from, $f->to]);
    }

    // ---------------------------------------------------------------- reports

    private function r_overview(ReportFilters $f, array $o): array
    {
        $t = $this->totals($f);
        $p = $f->compare ? $this->totals($f->previous()) : null;
        $net = $t['total'] - $t['refunded'];
        $pnet = $p ? $p['total'] - $p['refunded'] : 0;
        $avg = $t['orders'] ? intdiv($t['total'], $t['orders']) : 0;
        $pavg = $p && $p['orders'] ? intdiv($p['total'], $p['orders']) : 0;
        $perGuest = $t['guests'] ? intdiv($t['total'], $t['guests']) : 0;
        $kpis = [
            self::kpi('Net revenue', $net, 'money', 'tax included, refunds off', 'good', $p ? self::delta($net, $pnet) : null),
            self::kpi('Orders', $t['orders'], 'int', null, null, $p ? self::delta($t['orders'], $p['orders']) : null),
            self::kpi('Average order', $avg, 'money', null, null, $p ? self::delta($avg, $pavg) : null),
            self::kpi('Guests', $t['guests'], 'int', $perGuest ? 'avg '.number_format($perGuest / 100, 2).' each' : null, null, $p ? self::delta($t['guests'], $p['guests']) : null),
            self::kpi('Tax', $t['tax'], 'money'),
            self::kpi('Discounts', $t['discount'], 'money', self::pct($t['discount'], $t['total'] + $t['discount']).'% of sales before discounts', $t['discount'] > 0 ? 'warn' : null),
            self::kpi('Refunded', $t['refunded'], 'money', null, $t['refunded'] > 0 ? 'warn' : null),
            self::kpi('Voided orders', $t['voids'], 'int', null, $t['voids'] > 0 ? 'warn' : null),
        ];
        // revenue trend against the previous period, day by day
        $days = $this->dates($f);
        $now = $this->dailyNet($f);
        $series = [['name' => 'This period', 'data' => array_map(fn ($d) => self::m($now[$d] ?? 0), $days)]];
        if ($p) {
            $pf = $f->previous();
            $before = $this->dailyNet($pf);
            $series[] = ['name' => 'Previous period', 'data' => array_map(fn ($d) => self::m($before[Carbon::parse($d)->subDays($f->days())->toDateString()] ?? 0), $days), 'dashed' => true];
        }
        $h = $this->hours($f);
        $pay = $this->payments($f)->groupBy('tender')->map(fn ($g) => (int) $g->sum('amount_cents') - (int) $g->sum('refunded_cents'))->sortDesc();
        $types = $this->sales($f)->selectRaw('order_type, sum(total_cents - refunded_cents) n')->groupBy('order_type')->orderByDesc('n')->get();
        $top = $this->lines($f)->selectRaw('l.name, sum(l.qty) q, sum(l.total_cents) v')->groupBy('l.name')->orderByDesc('v')->limit(10)->get();
        $charts = [
            self::chart('trend', 'line', 'Net revenue by day', array_map(fn ($d) => Carbon::parse($d)->format('d M'), $days), $series),
            self::chart('hours', 'bar', 'Net sales by hour', array_map(fn ($i) => sprintf('%02d', $i), range(0, 23)), [['name' => 'Net sales', 'data' => array_map(fn ($x) => self::m($x['net']), $h)]]),
            self::chart('pay', 'doughnut', 'Payment mix', $pay->keys()->all(), [['name' => 'Net', 'data' => $pay->map(fn ($v) => self::m($v))->values()->all()]]),
            self::chart('types', 'doughnut', 'Order types', $types->map(fn ($x) => self::typeName($x->order_type))->all(), [['name' => 'Net', 'data' => $types->map(fn ($x) => self::m($x->n))->all()]]),
            self::chart('top', 'bar', 'Top items by revenue', $top->pluck('name')->all(), [['name' => 'Revenue', 'data' => $top->map(fn ($x) => self::m($x->v))->all()]], ['horizontal' => true]),
        ];
        $sites = $this->sales($f)->join('sites', 'sites.id', '=', 'sales.site_id')->selectRaw('sites.name, count(*) orders, sum(total_cents - refunded_cents) n')->groupBy('sites.name')->orderByDesc('n')->get();
        if ($sites->count() > 1) {
            $charts[] = self::chart('sites', 'bar', 'Net revenue by site', $sites->pluck('name')->all(), [['name' => 'Net', 'data' => $sites->map(fn ($x) => self::m($x->n))->all()]]);
        }
        $waiters = $this->sales($f)->selectRaw("coalesce(nullif(waiter,''),'—') w, count(*) orders, sum(total_cents - refunded_cents) n")->groupBy('w')->orderByDesc('n')->limit(8)->get();

        return [
            'kpis' => $kpis, 'charts' => $charts,
            'tables' => [
                self::table('Top items', [['name', 'Item', 'text'], ['qty', 'Quantity', 'qty'], ['value', 'Revenue', 'money']], $top->map(fn ($x) => ['name' => $x->name, 'qty' => (float) $x->q, 'value' => self::m($x->v)])->all()),
                self::table('Top waiters', [['name', 'Waiter', 'text'], ['orders', 'Orders', 'int'], ['net', 'Net revenue', 'money']], $waiters->map(fn ($x) => ['name' => $x->w, 'orders' => (int) $x->orders, 'net' => self::m($x->n)])->all()),
            ],
            'notes' => [$p ? 'Percentages compare with the '.$f->days().' days straight before '.$f->from.'.' : 'Comparison with the previous period is off.', 'Open any report in the list for the detail behind these figures.'],
        ];
    }

    private function r_daily_summary(ReportFilters $f, array $o): array
    {
        $rows = $this->sales($f)->selectRaw('business_date d, count(*) orders, coalesce(sum(guests),0) guests, sum(total_cents) total, sum(tax_cents) tax, sum(discount_cents) disc, sum(refunded_cents) ref')->groupBy('d')->orderBy('d')->get()->keyBy('d');
        $out = [];
        $tot = ['day' => 'Total', 'orders' => 0, 'guests' => 0, 'total' => 0, 'tax' => 0, 'discount' => 0, 'refunded' => 0, 'net' => 0];
        foreach ($this->dates($f) as $d) {
            $r = $rows[$d] ?? null;
            $row = ['day' => Carbon::parse($d)->format('D d M Y'), 'orders' => (int) ($r->orders ?? 0), 'guests' => (int) ($r->guests ?? 0), 'total' => self::m($r->total ?? 0), 'tax' => self::m($r->tax ?? 0), 'discount' => self::m($r->disc ?? 0), 'refunded' => self::m($r->ref ?? 0), 'net' => self::m(($r->total ?? 0) - ($r->ref ?? 0))];
            foreach (['orders', 'guests', 'total', 'tax', 'discount', 'refunded', 'net'] as $k) {
                $tot[$k] += $row[$k];
            }
            $out[] = $row;
        }
        foreach (['total', 'tax', 'discount', 'refunded', 'net'] as $k) {
            $tot[$k] = round($tot[$k], 2);
        }
        $best = collect($out)->sortByDesc('net')->first();

        return [
            'kpis' => [self::kpi('Net revenue', (int) round($tot['net'] * 100), 'money', null, 'good'), self::kpi('Orders', $tot['orders'], 'int'), self::kpi('Average per day', (int) round($tot['net'] * 100 / max(1, count($out))), 'money'), self::kpi('Best day', $best && $best['net'] > 0 ? $best['day'] : '—', 'text', $best && $best['net'] > 0 ? number_format($best['net'], 2) : null)],
            'charts' => [self::chart('daily', 'bar', 'Net revenue by day', array_column($out, 'day'), [['name' => 'Net', 'data' => array_column($out, 'net')]])],
            'tables' => [self::table('Day by day', [['day', 'Day', 'text'], ['orders', 'Orders', 'int'], ['guests', 'Guests', 'int'], ['total', 'Sales', 'money'], ['tax', 'Tax', 'money'], ['discount', 'Discounts', 'money'], ['refunded', 'Refunded', 'money'], ['net', 'Net', 'money']], $out, $tot)],
            'notes' => ['A day is the business date at the site: the date the order closed in the site\'s own time.'],
        ];
    }

    private function r_revenue_by_type(ReportFilters $f, array $o): array
    {
        $pay = $this->payments($f);
        $by = $pay->groupBy('tender')->map(fn ($g, $k) => ['name' => $k, 'count' => $g->count(), 'paid' => (int) $g->sum('amount_cents'), 'refunded' => (int) $g->sum('refunded_cents')])->sortByDesc('paid')->values();
        $paid = (int) $by->sum('paid');
        $ref = (int) $by->sum('refunded');
        $rows = $by->map(fn ($r) => ['name' => $r['name'], 'count' => $r['count'], 'paid' => self::m($r['paid']), 'refunded' => self::m($r['refunded']), 'net' => self::m($r['paid'] - $r['refunded']), 'share' => self::pct($r['paid'] - $r['refunded'], max(1, $paid - $ref))])->all();
        $days = $this->dates($f);
        $names = $by->pluck('name')->all();
        $series = [];
        foreach ($names as $n) {
            $d = $pay->where('tender', $n)->groupBy('business_date')->map(fn ($g) => (int) $g->sum('amount_cents') - (int) $g->sum('refunded_cents'));
            $series[] = ['name' => $n, 'data' => array_map(fn ($x) => self::m($d[$x] ?? 0), $days)];
        }

        return [
            'kpis' => [self::kpi('Net received', $paid - $ref, 'money', 'refunds taken off', 'good'), self::kpi('Payments', $pay->count(), 'int'), self::kpi('Payment types', count($rows), 'int'), self::kpi('Refunded', $ref, 'money', null, $ref > 0 ? 'warn' : null)],
            'charts' => [self::chart('mix', 'doughnut', 'Share of net received', $names, [['name' => 'Net', 'data' => array_column($rows, 'net')]]), self::chart('days', 'bar', 'Daily net by payment type', array_map(fn ($d) => Carbon::parse($d)->format('d M'), $days), $series, ['stacked' => true])],
            'tables' => [self::table('By payment type', [['name', 'Payment type', 'text'], ['count', 'Payments', 'int'], ['paid', 'Received', 'money'], ['refunded', 'Refunded', 'money'], ['net', 'Net', 'money'], ['share', 'Share %', 'pct']], $rows, ['name' => 'Total', 'count' => $pay->count(), 'paid' => self::m($paid), 'refunded' => self::m($ref), 'net' => self::m($paid - $ref), 'share' => 100.0])],
            'notes' => ['Payments of orders that closed in the period. Tax included; a refund reduces the type it was paid with.'],
        ];
    }

    private function r_revenue_per_hour(ReportFilters $f, array $o): array
    {
        $h = $this->hours($f);
        $net = array_sum(array_column($h, 'net'));
        $rows = [];
        foreach ($h as $i => $x) {
            $rows[] = ['hour' => sprintf('%02d:00', $i), 'orders' => $x['orders'], 'guests' => $x['guests'], 'net' => self::m($x['net']), 'avg' => $x['orders'] ? self::m(intdiv($x['net'], $x['orders'])) : 0.0, 'share' => self::pct($x['net'], max(1, $net))];
        }
        $peakH = null;
        foreach ($h as $i => $x) {
            if ($x['net'] > 0 && ($peakH === null || $x['net'] > $h[$peakH]['net'])) {
                $peakH = $i;
            }
        }
        $active = array_filter($rows, fn ($r) => $r['orders'] > 0);

        return [
            'kpis' => [self::kpi('Net sales', $net, 'money', null, 'good'), self::kpi('Orders', array_sum(array_column($h, 'orders')), 'int'), self::kpi('Busiest hour', $peakH === null ? '—' : sprintf('%02d:00', $peakH), 'text', $peakH === null ? null : number_format($h[$peakH]['net'] / 100, 2)), self::kpi('Trading hours', count($active), 'int', 'hours with sales')],
            'charts' => [self::chart('hours', 'bar', 'Net sales by hour', array_column($rows, 'hour'), [['name' => 'Net sales', 'data' => array_column($rows, 'net')]]), self::chart('orders', 'line', 'Orders by hour', array_column($rows, 'hour'), [['name' => 'Orders', 'data' => array_column($rows, 'orders')]], ['money' => false])],
            'tables' => [self::table('Hour by hour', [['hour', 'Hour', 'text'], ['orders', 'Orders', 'int'], ['guests', 'Guests', 'int'], ['net', 'Net sales', 'money'], ['avg', 'Average order', 'money'], ['share', 'Share %', 'pct']], array_values($active))],
            'notes' => ['An order counts in the hour it closed, in the site\'s own time. Net is the bill with tax, refunds taken off.'],
        ];
    }

    private function r_revenue_by_weekday(ReportFilters $f, array $o): array
    {
        $z = $this->zones($f);
        $grid = array_fill(1, 7, array_fill(0, 24, 0));
        $wd = array_fill(1, 7, ['net' => 0, 'orders' => 0, 'dates' => []]);
        foreach ($this->sales($f)->select('site_id', 'closed_at', 'business_date', 'total_cents', 'refunded_cents')->cursor() as $s) {
            $t = $this->local($s->closed_at, $z[$s->site_id] ?? 'UTC');
            if (! $t) {
                continue;
            }
            $n = (int) $s->total_cents - (int) $s->refunded_cents;
            $grid[$t->dayOfWeekIso][$t->hour] += $n;
            $wd[$t->dayOfWeekIso]['net'] += $n;
            $wd[$t->dayOfWeekIso]['orders']++;
            $wd[$t->dayOfWeekIso]['dates'][$s->business_date] = true;
        }
        $names = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
        $rows = [];
        foreach ($wd as $i => $x) {
            $d = count($x['dates']);
            $rows[] = ['day' => $names[$i], 'days' => $d, 'orders' => $x['orders'], 'net' => self::m($x['net']), 'perday' => $d ? self::m(intdiv($x['net'], $d)) : 0.0];
        }
        $heat = [];
        $hours = range(0, 23);
        $used = array_values(array_filter($hours, fn ($h) => array_sum(array_column($grid, $h)) > 0));
        $cols = [['day', 'Day', 'text']];
        foreach ($used as $h) {
            $cols[] = ['h'.$h, sprintf('%02d', $h), 'money'];
        }
        foreach ($grid as $i => $row) {
            $r = ['day' => $names[$i]];
            foreach ($used as $h) {
                $r['h'.$h] = self::m($row[$h]);
            }
            $heat[] = $r;
        }
        $best = collect($rows)->sortByDesc('perday')->first();
        $total = array_sum(array_column($wd, 'net'));

        return [
            'kpis' => [self::kpi('Net revenue', $total, 'money', null, 'good'), self::kpi('Best weekday', $best && $best['perday'] > 0 ? $best['day'] : '—', 'text', $best && $best['perday'] > 0 ? number_format($best['perday'], 2).' a day on average' : null)],
            'charts' => [self::chart('wd', 'bar', 'Average net per day, by weekday', array_column($rows, 'day'), [['name' => 'Average a day', 'data' => array_column($rows, 'perday')]]), self::chart('wdt', 'bar', 'Total net by weekday', array_column($rows, 'day'), [['name' => 'Net', 'data' => array_column($rows, 'net')]])],
            'tables' => [self::table('By weekday', [['day', 'Weekday', 'text'], ['days', 'Days traded', 'int'], ['orders', 'Orders', 'int'], ['net', 'Net', 'money'], ['perday', 'Average a day', 'money']], $rows), self::table('Heat table: net sales, weekday by hour', $cols, $heat, null, 'Darker is busier.')],
            'notes' => ['Days traded counts the dates that had at least one sale on that weekday.'],
        ];
    }

    private function r_revenue_by_site(ReportFilters $f, array $o): array
    {
        $sites = $this->sales($f)->join('sites', 'sites.id', '=', 'sales.site_id')->selectRaw('sites.id, sites.name, count(*) orders, coalesce(sum(guests),0) guests, sum(total_cents) total, sum(tax_cents) tax, sum(discount_cents) disc, sum(refunded_cents) ref')->groupBy('sites.id', 'sites.name')->orderByDesc('total')->get();
        $rows = $sites->map(fn ($s) => ['name' => $s->name, 'orders' => (int) $s->orders, 'guests' => (int) $s->guests, 'total' => self::m($s->total), 'discount' => self::m($s->disc), 'refunded' => self::m($s->ref), 'net' => self::m($s->total - $s->ref), 'avg' => $s->orders ? self::m(intdiv((int) $s->total, (int) $s->orders)) : 0.0])->all();
        $days = $this->dates($f);
        $daily = $this->sales($f)->selectRaw('site_id, business_date d, sum(total_cents - refunded_cents) n')->groupBy('site_id', 'd')->get()->groupBy('site_id');
        $series = $sites->map(fn ($s) => ['name' => $s->name, 'data' => array_map(fn ($d) => self::m(optional(($daily[$s->id] ?? collect())->firstWhere('d', $d))->n ?? 0), $days)])->all();
        $net = array_sum(array_column($rows, 'net'));

        return [
            'kpis' => [self::kpi('Net revenue', (int) round($net * 100), 'money', null, 'good'), self::kpi('Sites trading', count($rows), 'int'), self::kpi('Best site', $rows[0]['name'] ?? '—', 'text', $rows ? number_format($rows[0]['net'], 2) : null)],
            'charts' => [self::chart('sites', 'bar', 'Net revenue by site', array_column($rows, 'name'), [['name' => 'Net', 'data' => array_column($rows, 'net')]]), self::chart('trend', 'line', 'Daily net by site', array_map(fn ($d) => Carbon::parse($d)->format('d M'), $days), $series)],
            'tables' => [self::table('Sites compared', [['name', 'Site', 'text'], ['orders', 'Orders', 'int'], ['guests', 'Guests', 'int'], ['total', 'Sales', 'money'], ['discount', 'Discounts', 'money'], ['refunded', 'Refunded', 'money'], ['net', 'Net', 'money'], ['avg', 'Average order', 'money']], $rows)],
            'notes' => ['Only sites using '.$f->currency.' are compared here; pick another currency above to see the rest.'],
        ];
    }

    private function r_revenue_by_waiter(ReportFilters $f, array $o): array
    {
        $rows = $this->sales($f)->selectRaw("coalesce(nullif(waiter,''),'—') w, count(*) orders, coalesce(sum(guests),0) guests, sum(total_cents) total, sum(discount_cents) disc, sum(refunded_cents) ref")->groupBy('w')->orderByDesc('total')->get()
            ->map(fn ($x) => ['name' => $x->w, 'orders' => (int) $x->orders, 'guests' => (int) $x->guests, 'total' => self::m($x->total), 'discount' => self::m($x->disc), 'refunded' => self::m($x->ref), 'net' => self::m($x->total - $x->ref), 'avg' => $x->orders ? self::m(intdiv((int) $x->total, (int) $x->orders)) : 0.0])->all();
        $tot = ['name' => 'Total', 'orders' => array_sum(array_column($rows, 'orders')), 'guests' => array_sum(array_column($rows, 'guests')), 'total' => round(array_sum(array_column($rows, 'total')), 2), 'discount' => round(array_sum(array_column($rows, 'discount')), 2), 'refunded' => round(array_sum(array_column($rows, 'refunded')), 2), 'net' => round(array_sum(array_column($rows, 'net')), 2), 'avg' => 0.0];
        $tot['avg'] = $tot['orders'] ? round($tot['total'] / $tot['orders'], 2) : 0.0;
        $top = array_slice($rows, 0, 12);

        return [
            'kpis' => [self::kpi('Net revenue', (int) round($tot['net'] * 100), 'money', null, 'good'), self::kpi('Waiters', count($rows), 'int'), self::kpi('Top waiter', $rows[0]['name'] ?? '—', 'text', $rows ? number_format($rows[0]['net'], 2) : null), self::kpi('Average order', (int) round($tot['avg'] * 100), 'money')],
            'charts' => [self::chart('net', 'bar', 'Net revenue by waiter', array_column($top, 'name'), [['name' => 'Net', 'data' => array_column($top, 'net')]], ['horizontal' => true]), self::chart('avg', 'bar', 'Average order by waiter', array_column($top, 'name'), [['name' => 'Average order', 'data' => array_column($top, 'avg')]], ['horizontal' => true])],
            'tables' => [self::table('Revenue by waiter (tax included)', [['name', 'Waiter', 'text'], ['orders', 'Orders', 'int'], ['guests', 'Guests', 'int'], ['total', 'Sales', 'money'], ['discount', 'Discounts', 'money'], ['refunded', 'Refunded', 'money'], ['net', 'Net', 'money'], ['avg', 'Average order', 'money']], $rows, $tot)],
            'notes' => ['A waiter is whoever opened the order. Tips are not synced to the back office.'],
        ];
    }

    private function r_order_types(ReportFilters $f, array $o): array
    {
        $rows = $this->sales($f)->selectRaw('order_type t, count(*) orders, coalesce(sum(guests),0) guests, sum(total_cents) total, sum(refunded_cents) ref')->groupBy('t')->orderByDesc('total')->get();
        $net = (int) $rows->sum(fn ($x) => $x->total - $x->ref);
        $out = $rows->map(fn ($x) => ['name' => self::typeName($x->t), 'orders' => (int) $x->orders, 'guests' => (int) $x->guests, 'net' => self::m($x->total - $x->ref), 'avg' => $x->orders ? self::m(intdiv((int) $x->total, (int) $x->orders)) : 0.0, 'share' => self::pct($x->total - $x->ref, max(1, $net))])->all();
        $days = $this->dates($f);
        $daily = $this->sales($f)->selectRaw('order_type t, business_date d, sum(total_cents - refunded_cents) n')->groupBy('t', 'd')->get()->groupBy('t');
        $series = $rows->map(fn ($x) => ['name' => self::typeName($x->t), 'data' => array_map(fn ($d) => self::m(optional(($daily[$x->t] ?? collect())->firstWhere('d', $d))->n ?? 0), $days)])->all();

        return [
            'kpis' => [self::kpi('Net revenue', $net, 'money', null, 'good'), self::kpi('Order types', count($out), 'int'), self::kpi('Biggest', $out[0]['name'] ?? '—', 'text', $out ? $out[0]['share'].'% of revenue' : null)],
            'charts' => [self::chart('mix', 'doughnut', 'Share of net revenue', array_column($out, 'name'), [['name' => 'Net', 'data' => array_column($out, 'net')]]), self::chart('trend', 'bar', 'Daily net by order type', array_map(fn ($d) => Carbon::parse($d)->format('d M'), $days), $series, ['stacked' => true])],
            'tables' => [self::table('By order type', [['name', 'Order type', 'text'], ['orders', 'Orders', 'int'], ['guests', 'Guests', 'int'], ['net', 'Net', 'money'], ['avg', 'Average order', 'money'], ['share', 'Share %', 'pct']], $out)],
        ];
    }

    private function r_orders_by_payment(ReportFilters $f, array $o): array
    {
        $cap = 2000;
        $q = $this->sales($f)->join('sites', 'sites.id', '=', 'sales.site_id')->select('sales.site_id', 'sites.code', 'sales.pos_order_id', 'sales.closed_at', 'sales.order_type', 'sales.waiter', 'sales.table_label', 'sales.total_cents')->orderByDesc('sales.closed_at');
        $total = (clone $q)->count();
        $rows = $q->limit($cap)->get();
        $pay = DB::table('sale_payments')->whereIn('site_id', $f->siteIds)->whereIn('pos_order_id', $rows->pluck('pos_order_id'))->get()->groupBy(fn ($p) => $p->site_id.':'.$p->pos_order_id);
        $out = $rows->map(fn ($s) => ['site' => $s->code, 'order' => '#'.$s->pos_order_id, 'at' => substr((string) $s->closed_at, 0, 16), 'where' => self::typeName($s->order_type).($s->table_label ? ' · '.$s->table_label : ''), 'waiter' => $s->waiter ?: '—', 'total' => self::m($s->total_cents),
            'paid_with' => ($pay[$s->site_id.':'.$s->pos_order_id] ?? collect())->map(fn ($p) => ($p->tender_label ?: $p->method ?: 'Other').' '.number_format($p->amount_cents / 100, 2))->implode(', ') ?: '—'])->all();
        $by = DB::table('sale_payments')->whereIn('site_id', $f->siteIds)->whereIn('pos_order_id', $rows->pluck('pos_order_id'))->selectRaw("coalesce(nullif(tender_label,''), method, 'Other') t, count(*) c")->groupBy('t')->orderByDesc('c')->get();

        return [
            'kpis' => [self::kpi('Orders', $total, 'int'), self::kpi('Total', (int) $rows->sum('total_cents'), 'money', $total > $cap ? 'first '.$cap.' orders' : null, 'good')],
            'charts' => [self::chart('mix', 'doughnut', 'Payments on these orders', $by->pluck('t')->all(), [['name' => 'Payments', 'data' => $by->pluck('c')->map(fn ($v) => (int) $v)->all()]], ['money' => false])],
            'tables' => [self::table('Paid orders', [['site', 'Site', 'text'], ['order', 'Order', 'text'], ['at', 'Closed (UTC)', 'text'], ['where', 'Where', 'text'], ['waiter', 'Waiter', 'text'], ['total', 'Total', 'money'], ['paid_with', 'Paid with', 'text']], $out, null, $total > $cap ? 'Showing the latest '.$cap.' of '.$total.'. Narrow the dates to see the rest.' : null)],
        ];
    }

    private function r_item_sales(ReportFilters $f, array $o): array
    {
        $col = ['item' => 'l.name', 'category' => "coalesce(nullif(l.category,''),'Uncategorised')", 'size' => "coalesce(nullif(l.size,''),'—')"][$o['by']];
        $label = ['item' => 'Item', 'category' => 'Category', 'size' => 'Size'][$o['by']];
        $rows = $this->lines($f)->selectRaw("$col as n, sum(l.qty) q, sum(l.total_cents) v, count(distinct l.sale_id) orders")->groupBy('n')->orderByDesc('v')->get();
        $total = (int) $rows->sum('v');
        $out = $rows->map(fn ($x) => ['name' => $x->n, 'orders' => (int) $x->orders, 'qty' => round((float) $x->q, 3), 'value' => self::m($x->v), 'avg' => $x->q > 0 ? self::m((int) round($x->v / $x->q)) : 0.0, 'share' => self::pct($x->v, max(1, $total))])->all();
        $top = array_slice($out, 0, 12);
        $abc = [];
        $run = 0;
        foreach ($rows as $x) {   // Pareto: how many items make up 80% of revenue
            $run += (int) $x->v;
            $abc[] = $run;
        }
        $n80 = 0;
        foreach ($abc as $i => $v) {
            if ($v >= $total * 0.8) {
                $n80 = $i + 1;
                break;
            }
        }
        $charts = [self::chart('top', 'bar', 'Top by revenue', array_column($top, 'name'), [['name' => 'Revenue', 'data' => array_column($top, 'value')]], ['horizontal' => true]), self::chart('share', 'doughnut', 'Share of revenue (top 8)', array_column(array_slice($out, 0, 8), 'name'), [['name' => 'Revenue', 'data' => array_column(array_slice($out, 0, 8), 'value')]])];

        return [
            'kpis' => [self::kpi('Item revenue', $total, 'money', 'before order-level discounts and tax', 'good'), self::kpi('Units sold', round((float) $rows->sum('q'), 3), 'int'), self::kpi('Best seller', $out[0]['name'] ?? '—', 'text', $out ? 'by revenue' : null), self::kpi('Make up 80% of revenue', $n80, 'int', strtolower($label).'s')],
            'charts' => $charts,
            'tables' => [self::table('Sales by '.strtolower($label), [['name', $label, 'text'], ['orders', 'Orders', 'int'], ['qty', 'Quantity', 'qty'], ['value', 'Revenue', 'money'], ['avg', 'Average price', 'money'], ['share', 'Share %', 'pct']], $out, ['name' => 'Total', 'orders' => '', 'qty' => round((float) $rows->sum('q'), 3), 'value' => self::m($total), 'avg' => '', 'share' => 100.0])],
            'notes' => ['Line totals as sent by the till. Order-level discounts, surcharges, tax and rounding make up the difference to the bills.'],
        ];
    }

    private function r_discounts(ReportFilters $f, array $o): array
    {
        $q = $this->sales($f)->where(fn ($w) => $w->where('discount_cents', '!=', 0)->orWhere('fee_cents', '!=', 0));
        $rows = (clone $q)->join('sites', 'sites.id', '=', 'sales.site_id')->select('sites.code', 'sales.pos_order_id', 'sales.closed_at', 'sales.waiter', 'sales.subtotal_cents', 'sales.discount_cents', 'sales.fee_cents', 'sales.total_cents')->orderByDesc('sales.discount_cents')->limit(1000)->get();
        $disc = (int) (clone $q)->sum('discount_cents');
        $fee = (int) (clone $q)->sum('fee_cents');
        $all = $this->totals($f);
        $by = (clone $q)->selectRaw("coalesce(nullif(waiter,''),'—') w, count(*) c, sum(discount_cents) d, sum(fee_cents) s, sum(subtotal_cents) sub")->groupBy('w')->orderByDesc('d')->get();
        $days = $this->dates($f);
        $daily = (clone $q)->selectRaw('business_date d, sum(discount_cents) x')->groupBy('d')->pluck('x', 'd');

        return [
            'kpis' => [self::kpi('Discounts given', $disc, 'money', self::pct($disc, $all['total'] + $disc).'% of sales before discounts', $disc > 0 ? 'warn' : null), self::kpi('Surcharges added', $fee, 'money'), self::kpi('Orders affected', (clone $q)->count(), 'int', self::pct((clone $q)->count(), max(1, $all['orders'])).'% of orders')],
            'charts' => [self::chart('waiter', 'bar', 'Discounts by waiter', $by->pluck('w')->take(12)->all(), [['name' => 'Discounts', 'data' => $by->take(12)->map(fn ($x) => self::m($x->d))->all()]], ['horizontal' => true]), self::chart('days', 'line', 'Discounts by day', array_map(fn ($d) => Carbon::parse($d)->format('d M'), $days), [['name' => 'Discounts', 'data' => array_map(fn ($d) => self::m($daily[$d] ?? 0), $days)]])],
            'tables' => [
                self::table('By waiter', [['name', 'Waiter', 'text'], ['orders', 'Orders', 'int'], ['disc', 'Discounts', 'money'], ['fee', 'Surcharges', 'money'], ['rate', 'Discount % of items', 'pct']], $by->map(fn ($x) => ['name' => $x->w, 'orders' => (int) $x->c, 'disc' => self::m($x->d), 'fee' => self::m($x->s), 'rate' => self::pct($x->d, max(1, $x->sub))])->all()),
                self::table('Orders with a discount or surcharge', [['site', 'Site', 'text'], ['order', 'Order', 'text'], ['at', 'Closed (UTC)', 'text'], ['waiter', 'Waiter', 'text'], ['items', 'Items', 'money'], ['disc', 'Discount', 'money'], ['fee', 'Surcharge', 'money'], ['total', 'Total', 'money']],
                    $rows->map(fn ($s) => ['site' => $s->code, 'order' => '#'.$s->pos_order_id, 'at' => substr((string) $s->closed_at, 0, 16), 'waiter' => $s->waiter ?: '—', 'items' => self::m($s->subtotal_cents), 'disc' => self::m($s->discount_cents), 'fee' => self::m($s->fee_cents), 'total' => self::m($s->total_cents)])->all(), null, $rows->count() >= 1000 ? 'Showing the 1000 largest.' : null),
            ],
            'notes' => ['The back office sees the discount total per order, not which discount rule was used. See the POS report for rule names.'],
        ];
    }

    private function r_sensitive(ReportFilters $f, array $o): array
    {
        $void = $this->sales($f, true)->join('sites', 'sites.id', '=', 'sales.site_id')->select('sites.code', 'sales.pos_order_id', 'sales.closed_at', 'sales.waiter', 'sales.void_reason')->orderByDesc('sales.closed_at')->limit(1000)->get();
        $ref = DB::table('sale_refunds as r')->join('sites', 'sites.id', '=', 'r.site_id')->leftJoin('sales', fn ($j) => $j->on('sales.site_id', '=', 'r.site_id')->on('sales.pos_order_id', '=', 'r.pos_order_id'))
            ->whereIn('r.site_id', $f->siteIds)->where(fn ($w) => $w->where('sales.currency', $f->currency)->orWhereNull('sales.id'))->whereBetween('r.refunded_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])
            ->select('sites.code', 'r.pos_order_id', 'r.refunded_at', 'r.amount_cents', 'sales.waiter')->orderByDesc('r.refunded_at')->limit(1000)->get();
        $reasons = $void->groupBy(fn ($v) => $v->void_reason ?: 'No reason given')->map->count()->sortDesc();
        $closed = $this->totals($f);
        $days = $this->dates($f);
        $vd = $this->sales($f, true)->selectRaw('business_date d, count(*) c')->groupBy('d')->pluck('c', 'd');
        $rd = $ref->groupBy(fn ($r) => substr((string) $r->refunded_at, 0, 10))->map(fn ($g) => (int) $g->sum('amount_cents'));

        return [
            'kpis' => [self::kpi('Voided orders', $void->count(), 'int', self::pct($void->count(), max(1, $closed['orders'] + $void->count())).'% of orders', $void->count() ? 'warn' : 'good'), self::kpi('Refunds', $ref->count(), 'int', null, $ref->count() ? 'warn' : 'good'), self::kpi('Refunded value', (int) $ref->sum('amount_cents'), 'money'), self::kpi('Top void reason', $reasons->keys()->first() ?? '—', 'text')],
            'charts' => [self::chart('reasons', 'doughnut', 'Void reasons', $reasons->keys()->all(), [['name' => 'Voids', 'data' => $reasons->values()->all()]], ['money' => false]), self::chart('days', 'bar', 'Refunded value by day', array_map(fn ($d) => Carbon::parse($d)->format('d M'), $days), [['name' => 'Refunded', 'data' => array_map(fn ($d) => self::m($rd[$d] ?? 0), $days)]])],
            'tables' => [
                self::table('Voided orders', [['site', 'Site', 'text'], ['order', 'Order', 'text'], ['at', 'When (UTC)', 'text'], ['waiter', 'Waiter', 'text'], ['reason', 'Reason', 'text']], $void->map(fn ($v) => ['site' => $v->code, 'order' => '#'.$v->pos_order_id, 'at' => substr((string) $v->closed_at, 0, 16), 'waiter' => $v->waiter ?: '—', 'reason' => $v->void_reason ?: '—'])->all()),
                self::table('Refunds', [['site', 'Site', 'text'], ['order', 'Order', 'text'], ['at', 'When (UTC)', 'text'], ['waiter', 'Waiter', 'text'], ['amount', 'Amount', 'money']], $ref->map(fn ($r) => ['site' => $r->code, 'order' => $r->pos_order_id ? '#'.$r->pos_order_id : '—', 'at' => substr((string) $r->refunded_at, 0, 16), 'waiter' => $r->waiter ?: '—', 'amount' => self::m($r->amount_cents)])->all()),
            ],
            'notes' => ['Who authorised each operation is on the till\'s own sensitive-operations report.'],
        ];
    }

    private function r_shift_totals(ReportFilters $f, array $o): array
    {
        $rows = DB::table('shifts')->join('sites', 'sites.id', '=', 'shifts.site_id')->whereIn('shifts.site_id', $f->siteIds)->where('sites.currency', $f->currency)->whereBetween('shifts.opened_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])
            ->select('sites.code', 'shifts.*')->orderByDesc('shifts.opened_at')->limit(1000)->get();
        $closed = $rows->where('status', 'closed');
        $var = (int) $closed->sum('variance_cents');
        $out = $rows->map(fn ($s) => ['site' => $s->code, 'shift' => '#'.$s->pos_shift_id, 'cashier' => $s->cashier ?: '—', 'opened' => substr((string) $s->opened_at, 0, 16), 'closed' => $s->closed_at ? substr((string) $s->closed_at, 0, 16) : 'open', 'opening' => self::m($s->opening_cents),
            'expected' => $s->expected_cents === null ? null : self::m($s->expected_cents), 'counted' => $s->counted_cents === null ? null : self::m($s->counted_cents), 'variance' => $s->variance_cents === null ? null : self::m($s->variance_cents)])->all();
        $short = $closed->filter(fn ($s) => (int) $s->variance_cents < 0);
        $cash = $closed->groupBy(fn ($s) => $s->cashier ?: '—')->map(fn ($g) => (int) $g->sum('variance_cents'));
        $chart = $closed->sortBy('opened_at')->take(40);

        return [
            'kpis' => [self::kpi('Shifts', $rows->count(), 'int', $rows->where('status', 'open')->count().' still open'), self::kpi('Net variance', $var, 'money', 'counted − expected', $var < 0 ? 'warn' : ($var > 0 ? null : 'good')), self::kpi('Shifts short', $short->count(), 'int', null, $short->count() ? 'warn' : 'good'), self::kpi('Cash counted', (int) $closed->sum('counted_cents'), 'money')],
            'charts' => [self::chart('var', 'bar', 'Variance by shift', $chart->map(fn ($s) => $s->code.' #'.$s->pos_shift_id)->values()->all(), [['name' => 'Variance', 'data' => $chart->map(fn ($s) => self::m((int) $s->variance_cents))->values()->all()]]), self::chart('cashier', 'bar', 'Variance by cashier', $cash->keys()->all(), [['name' => 'Variance', 'data' => $cash->map(fn ($v) => self::m($v))->values()->all()]])],
            'tables' => [self::table('Till shifts', [['site', 'Site', 'text'], ['shift', 'Shift', 'text'], ['cashier', 'Cashier', 'text'], ['opened', 'Opened (UTC)', 'text'], ['closed', 'Closed (UTC)', 'text'], ['opening', 'Opening float', 'money'], ['expected', 'Expected', 'money'], ['counted', 'Counted', 'money'], ['variance', 'Variance', 'money']], $out)],
            'notes' => ['Shifts are listed by the day they opened. A negative variance means less cash was counted than expected.'],
        ];
    }

    private function r_cash_movements(ReportFilters $f, array $o): array
    {
        $rows = DB::table('cash_movements as c')->join('sites', 'sites.id', '=', 'c.site_id')->whereIn('c.site_id', $f->siteIds)->where('sites.currency', $f->currency)->whereBetween('c.occurred_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])
            ->select('sites.code', 'c.*')->orderByDesc('c.occurred_at')->limit(2000)->get();
        $by = $rows->groupBy('type')->map(fn ($g, $t) => ['name' => ucfirst(str_replace('_', ' ', $t)), 'count' => $g->count(), 'amount' => self::m((int) $g->sum('amount_cents'))])->values()->all();
        $in = (int) $rows->whereIn('type', ['deposit', 'cash_in', 'float'])->sum('amount_cents');
        $out = (int) $rows->whereIn('type', ['withdrawal', 'cash_out', 'payout'])->sum('amount_cents');

        return [
            'kpis' => [self::kpi('Movements', $rows->count(), 'int'), self::kpi('Cash put in', $in, 'money'), self::kpi('Cash taken out', $out, 'money', null, $out > 0 ? 'warn' : null)],
            'charts' => [self::chart('by', 'bar', 'By type', array_column($by, 'name'), [['name' => 'Amount', 'data' => array_column($by, 'amount')]])],
            'tables' => [self::table('By type', [['name', 'Type', 'text'], ['count', 'Movements', 'int'], ['amount', 'Amount', 'money']], $by), self::table('Every movement', [['site', 'Site', 'text'], ['at', 'When (UTC)', 'text'], ['type', 'Type', 'text'], ['amount', 'Amount', 'money'], ['reason', 'Reason', 'text']],
                $rows->map(fn ($c) => ['site' => $c->code, 'at' => substr((string) $c->occurred_at, 0, 16), 'type' => ucfirst(str_replace('_', ' ', $c->type)), 'amount' => self::m($c->amount_cents), 'reason' => $c->reason ?: '—'])->all())],
        ];
    }

    private function r_staff_accounts(ReportFilters $f, array $o): array
    {
        $rows = DB::table('house_entries as h')->join('sites', 'sites.id', '=', 'h.site_id')->whereIn('h.site_id', $f->siteIds)->where('sites.currency', $f->currency)->whereBetween('h.occurred_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])
            ->select('sites.code', 'h.*')->orderByDesc('h.occurred_at')->limit(2000)->get();
        $charge = (int) $rows->where('type', 'charge')->sum('amount_cents');
        $repaid = (int) $rows->where('type', 'repayment')->sum('amount_cents');
        $by = $rows->groupBy(fn ($r) => $r->account_name ?: ($r->employee ?: 'Unnamed'))->map(fn ($g, $n) => ['name' => $n, 'charged' => self::m((int) $g->where('type', 'charge')->sum('amount_cents')), 'repaid' => self::m((int) $g->where('type', 'repayment')->sum('amount_cents')),
            'balance' => self::m((int) $g->where('type', 'charge')->sum('amount_cents') - (int) $g->where('type', 'repayment')->sum('amount_cents'))])->sortByDesc('charged')->values()->all();

        return [
            'kpis' => [self::kpi('Charged', $charge, 'money'), self::kpi('Repaid', $repaid, 'money'), self::kpi('Change in owed', $charge - $repaid, 'money', 'in this period', $charge > $repaid ? 'warn' : 'good'), self::kpi('Accounts', count($by), 'int')],
            'charts' => [self::chart('by', 'bar', 'Charged and repaid by account', array_column(array_slice($by, 0, 12), 'name'), [['name' => 'Charged', 'data' => array_column(array_slice($by, 0, 12), 'charged')], ['name' => 'Repaid', 'data' => array_column(array_slice($by, 0, 12), 'repaid')]])],
            'tables' => [self::table('By account', [['name', 'Account', 'text'], ['charged', 'Charged', 'money'], ['repaid', 'Repaid', 'money'], ['balance', 'Change', 'money']], $by), self::table('Every entry', [['site', 'Site', 'text'], ['at', 'When (UTC)', 'text'], ['type', 'Type', 'text'], ['account', 'Account', 'text'], ['amount', 'Amount', 'money'], ['order', 'Order', 'text'], ['note', 'Note', 'text']],
                $rows->map(fn ($h) => ['site' => $h->code, 'at' => substr((string) $h->occurred_at, 0, 16), 'type' => ucfirst($h->type), 'account' => $h->account_name ?: ($h->employee ?: '—'), 'amount' => self::m($h->amount_cents), 'order' => $h->pos_order_id ? '#'.$h->pos_order_id : '—', 'note' => $h->note ?: '—'])->all())],
        ];
    }

    private function r_account_registry(ReportFilters $f, array $o): array
    {
        $cap = 3000;
        $q = $this->sales($f)->join('sites', 'sites.id', '=', 'sales.site_id')->select('sites.code', 'sales.pos_order_id', 'sales.closed_at', 'sales.order_type', 'sales.table_label', 'sales.waiter', 'sales.guests', 'sales.subtotal_cents', 'sales.discount_cents', 'sales.fee_cents', 'sales.tax_cents', 'sales.total_cents', 'sales.refunded_cents', 'sales.paid_cents')->orderByDesc('sales.closed_at');
        $n = (clone $q)->count();
        $rows = $q->limit($cap)->get();
        $sum = fn ($k) => (int) $rows->sum($k);

        return [
            'kpis' => [self::kpi('Receipts', $n, 'int', $n > $cap ? 'first '.$cap.' listed' : null), self::kpi('Total', $sum('total_cents'), 'money', 'tax included', 'good'), self::kpi('Tax', $sum('tax_cents'), 'money'), self::kpi('Refunded', $sum('refunded_cents'), 'money', null, $sum('refunded_cents') > 0 ? 'warn' : null)],
            'tables' => [self::table('Receipts', [['site', 'Site', 'text'], ['order', 'Order', 'text'], ['at', 'Closed (UTC)', 'text'], ['where', 'Where', 'text'], ['waiter', 'Waiter', 'text'], ['guests', 'Guests', 'int'], ['subtotal', 'Items', 'money'], ['adj', 'Discount (−) / surcharge (+)', 'money'], ['tax', 'Tax', 'money'], ['total', 'Total', 'money'], ['paid', 'Paid', 'money'], ['refunded', 'Refunded', 'money']],
                $rows->map(fn ($s) => ['site' => $s->code, 'order' => '#'.$s->pos_order_id, 'at' => substr((string) $s->closed_at, 0, 16), 'where' => self::typeName($s->order_type).($s->table_label ? ' · '.$s->table_label : ''), 'waiter' => $s->waiter ?: '—', 'guests' => (int) $s->guests,
                    'subtotal' => self::m($s->subtotal_cents), 'adj' => self::m($s->fee_cents - $s->discount_cents), 'tax' => self::m($s->tax_cents), 'total' => self::m($s->total_cents), 'paid' => self::m($s->paid_cents), 'refunded' => self::m($s->refunded_cents)])->all(),
                ['site' => 'Total', 'order' => '', 'at' => '', 'where' => '', 'waiter' => '', 'guests' => (int) $rows->sum('guests'), 'subtotal' => self::m($sum('subtotal_cents')), 'adj' => self::m($sum('fee_cents') - $sum('discount_cents')), 'tax' => self::m($sum('tax_cents')), 'total' => self::m($sum('total_cents')), 'paid' => self::m($sum('paid_cents')), 'refunded' => self::m($sum('refunded_cents'))],
                $n > $cap ? 'Showing the latest '.$cap.' of '.$n.'. Narrow the dates to see the rest.' : null)],
        ];
    }

    private function writeOffs(ReportFilters $f)
    {
        return DB::table('pos_write_offs')->whereIn('pos_write_offs.site_id', $f->siteIds)->where(fn ($w) => $w->where('pos_write_offs.currency', $f->currency)->orWhereNull('pos_write_offs.currency'))->whereBetween('pos_write_offs.business_date', [$f->from, $f->to]);
    }

    private function r_tips(ReportFilters $f, array $o): array
    {
        $z = $this->zones($f);
        $rows = DB::table('tips')->whereIn('site_id', $f->siteIds)->where('currency', $f->currency)->whereNull('voided_at')->where('amount_cents', '>', 0)
            ->whereBetween('occurred_at', [Carbon::parse($f->from)->subDay()->toDateString().' 00:00:00', Carbon::parse($f->to)->addDay()->toDateString().' 23:59:59'])->get()
            ->filter(function ($t) use ($z, $f) {
                $d = $this->local($t->occurred_at, $z[$t->site_id] ?? 'UTC')?->toDateString();

                return $d !== null && $d >= $f->from && $d <= $f->to;
            });
        $sum = fn ($c, $k) => (int) $c->where('kind', $k)->sum('amount_cents');
        $tip = $sum($rows, 'tip');
        $ch = $sum($rows, 'charity');
        $by = $rows->groupBy(fn ($t) => $t->tender_label ?: ($t->method ?: 'Other'))->map(fn ($g, $n) => ['name' => $n, 'count' => $g->count(), 'tips' => self::m($sum($g, 'tip')), 'charity' => self::m($sum($g, 'charity')), 'total' => self::m((int) $g->sum('amount_cents'))])->sortByDesc('total')->values()->all();
        $w = $rows->where('kind', 'tip')->groupBy(fn ($t) => $t->waiter ?: '—')->map(fn ($g, $n) => ['name' => $n, 'count' => $g->count(), 'tips' => self::m((int) $g->sum('amount_cents'))])->sortByDesc('tips')->values()->all();
        $days = $this->dates($f);
        $daily = $rows->groupBy(fn ($t) => $this->local($t->occurred_at, $z[$t->site_id] ?? 'UTC')->toDateString())->map(fn ($g) => (int) $g->sum('amount_cents'));

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Tips', $tip, 'money', null, 'good'), self::kpi('Charitable contributions', $ch, 'money'), self::kpi('Total', $tip + $ch, 'money'), self::kpi('Average tip', $rows->where('kind', 'tip')->count() ? intdiv($tip, $rows->where('kind', 'tip')->count()) : 0, 'money')],
            'charts' => [self::chart('days', 'bar', 'Tips and contributions by day', array_map(fn ($d) => Carbon::parse($d)->format('d M'), $days), [['name' => 'Total', 'data' => array_map(fn ($d) => self::m($daily[$d] ?? 0), $days)]]), self::chart('mix', 'doughnut', 'By payment type', array_column($by, 'name'), [['name' => 'Total', 'data' => array_column($by, 'total')]]),
                self::chart('waiter', 'bar', 'Tips by waiter', array_column(array_slice($w, 0, 12), 'name'), [['name' => 'Tips', 'data' => array_column(array_slice($w, 0, 12), 'tips')]], ['horizontal' => true])],
            'tables' => [self::table('By payment type', [['name', 'Payment type', 'text'], ['count', 'Entries', 'int'], ['tips', 'Tips', 'money'], ['charity', 'Charity', 'money'], ['total', 'Total', 'money']], $by, ['name' => 'Total', 'count' => $rows->count(), 'tips' => self::m($tip), 'charity' => self::m($ch), 'total' => self::m($tip + $ch)]),
                self::table('Tips by waiter', [['name', 'Waiter', 'text'], ['count', 'Tips', 'int'], ['tips', 'Amount', 'money']], $w)],
            'notes' => ['Tips are shown by the way the guest paid. They are not added to sales or tax. Cancelled entries are left out.'],
        ];
    }

    private function r_written_off(ReportFilters $f, array $o): array
    {
        $rows = $this->writeOffs($f)->orderByDesc('pos_write_offs.occurred_at')->limit(3000)->get();
        $total = (int) $rows->sum('value_cents');
        $reasons = $rows->groupBy(fn ($r) => $r->reason ?: 'No reason code')->map(fn ($g, $n) => ['reason' => $n, 'lines' => $g->count(), 'qty' => round((float) $g->sum('qty'), 3), 'value' => self::m((int) $g->sum('value_cents'))])->sortByDesc('value')->values()->all();
        $bearer = $rows->groupBy(fn ($r) => ucfirst($r->bearer_type).($r->bearer ? ': '.$r->bearer : ''))->map(fn ($g, $n) => ['name' => $n, 'lines' => $g->count(), 'value' => self::m((int) $g->sum('value_cents'))])->sortByDesc('value')->values()->all();
        $days = $this->dates($f);
        $daily = $rows->groupBy('business_date')->map(fn ($g) => (int) $g->sum('value_cents'));

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Written off', $total, 'money', 'at menu price', $total > 0 ? 'warn' : null), self::kpi('Lines', $rows->count(), 'int'), self::kpi('Biggest reason', $reasons[0]['reason'] ?? '—', 'text'), self::kpi('Without revenue', (int) $rows->where('source', 'complimentary')->sum('value_cents'), 'money', 'complimentary orders')],
            'charts' => [self::chart('reasons', 'doughnut', 'Value by reason', array_column($reasons, 'reason'), [['name' => 'Value', 'data' => array_column($reasons, 'value')]]), self::chart('days', 'bar', 'Written off by day', array_map(fn ($d) => Carbon::parse($d)->format('d M'), $days), [['name' => 'Value', 'data' => array_map(fn ($d) => self::m($daily[$d] ?? 0), $days)]])],
            'tables' => [self::table('By reason', [['reason', 'Reason', 'text'], ['lines', 'Lines', 'int'], ['qty', 'Quantity', 'qty'], ['value', 'Value', 'money']], $reasons, ['reason' => 'Total', 'lines' => $rows->count(), 'qty' => round((float) $rows->sum('qty'), 3), 'value' => self::m($total)]),
                self::table('Who bears the cost', [['name', 'Cost put on', 'text'], ['lines', 'Lines', 'int'], ['value', 'Value', 'money']], $bearer),
                self::table('Every line', [['at', 'When (UTC)', 'text'], ['order', 'Order', 'text'], ['item', 'Item', 'text'], ['qty', 'Qty', 'qty'], ['value', 'Value', 'money'], ['reason', 'Reason', 'text'], ['bearer', 'Cost put on', 'text'], ['by', 'By', 'text']],
                    $rows->map(fn ($r) => ['at' => substr((string) $r->occurred_at, 0, 16), 'order' => $r->pos_order_id ? '#'.$r->pos_order_id : '—', 'item' => $r->item, 'qty' => (float) $r->qty, 'value' => self::m($r->value_cents), 'reason' => $r->reason ?: '—', 'bearer' => ucfirst($r->bearer_type).($r->bearer ? ': '.$r->bearer : ''), 'by' => $r->by ?: '—'])->all())],
            'notes' => ['Orders paid with a complimentary account are listed as "Without revenue", at menu price.'],
        ];
    }

    private function r_consumption(ReportFilters $f, array $o): array
    {
        $col = ['item' => 'l.name', 'category' => "coalesce(nullif(l.category,''),'Uncategorised')", 'size' => "coalesce(nullif(l.size,''),'—')"][$o['by']];
        $label = ['item' => 'Item', 'category' => 'Category', 'size' => 'Size'][$o['by']];
        $sold = $this->lines($f)->selectRaw("$col as n, sum(l.qty) q, sum(l.total_cents) v")->groupBy('n')->get()->keyBy('n');
        $wcol = ['item' => 'item', 'category' => "coalesce(nullif(category,''),'Uncategorised')", 'size' => "'—'"][$o['by']];
        $off = $this->writeOffs($f)->selectRaw("$wcol as n, sum(qty) q, sum(value_cents) v")->groupBy('n')->get()->keyBy('n');
        $rows = [];
        foreach ($sold->keys()->merge($off->keys())->unique() as $n) {
            $sq = (float) ($sold[$n]->q ?? 0);
            $oq = (float) ($off[$n]->q ?? 0);
            $rows[] = ['name' => $n, 'sold' => round($sq, 3), 'sold_value' => self::m($sold[$n]->v ?? 0), 'off' => round($oq, 3), 'off_value' => self::m($off[$n]->v ?? 0), 'total' => round($sq + $oq, 3), 'off_pct' => self::pct($oq, max(0.0001, $sq + $oq))];
        }
        usort($rows, fn ($a, $b) => $b['total'] <=> $a['total']);
        $sq = array_sum(array_column($rows, 'sold'));
        $oq = array_sum(array_column($rows, 'off'));
        $top = array_slice($rows, 0, 12);

        return [
            'kpis' => [self::kpi('Units out', round($sq + $oq, 3), 'int', 'sold and written off'), self::kpi('Sold', round($sq, 3), 'int'), self::kpi('Written off', round($oq, 3), 'int', self::pct($oq, max(0.0001, $sq + $oq)).'% of units', $oq > 0 ? 'warn' : null)],
            'charts' => [self::chart('out', 'bar', 'Units out by '.strtolower($label), array_column($top, 'name'), [['name' => 'Sold', 'data' => array_column($top, 'sold')], ['name' => 'Written off', 'data' => array_column($top, 'off')]], ['money' => false, 'stacked' => true, 'horizontal' => true])],
            'tables' => [self::table('Consumption by '.strtolower($label), [['name', $label, 'text'], ['sold', 'Sold', 'qty'], ['sold_value', 'Sales value', 'money'], ['off', 'Written off', 'qty'], ['off_value', 'Write-off value', 'money'], ['total', 'Total out', 'qty'], ['off_pct', 'Written off %', 'pct']], $rows)],
            'notes' => ['Sales are as sent by the till; write-offs are at menu price.'],
        ];
    }

    private function r_staff_meals(ReportFilters $f, array $o): array
    {
        $rows = $this->writeOffs($f)->where('bearer_type', 'employee')->orderByDesc('pos_write_offs.occurred_at')->limit(3000)->get();
        $by = $rows->groupBy(fn ($r) => $r->bearer ?: 'Unnamed')->map(fn ($g, $n) => ['name' => $n, 'lines' => $g->count(), 'qty' => round((float) $g->sum('qty'), 3), 'value' => self::m((int) $g->sum('value_cents'))])->sortByDesc('value')->values()->all();
        $days = $this->dates($f);
        $daily = $rows->groupBy('business_date')->map(fn ($g) => (int) $g->sum('value_cents'));

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Meals value', (int) $rows->sum('value_cents'), 'money', 'at menu price'), self::kpi('Lines', $rows->count(), 'int'), self::kpi('Employees', count($by), 'int')],
            'charts' => [self::chart('who', 'bar', 'Value by employee', array_column(array_slice($by, 0, 12), 'name'), [['name' => 'Value', 'data' => array_column(array_slice($by, 0, 12), 'value')]], ['horizontal' => true]), self::chart('days', 'line', 'Meals by day', array_map(fn ($d) => Carbon::parse($d)->format('d M'), $days), [['name' => 'Value', 'data' => array_map(fn ($d) => self::m($daily[$d] ?? 0), $days)]])],
            'tables' => [self::table('By employee', [['name', 'Employee', 'text'], ['lines', 'Lines', 'int'], ['qty', 'Quantity', 'qty'], ['value', 'Value', 'money']], $by, ['name' => 'Total', 'lines' => $rows->count(), 'qty' => round((float) $rows->sum('qty'), 3), 'value' => self::m((int) $rows->sum('value_cents'))]),
                self::table('Every line', [['at', 'When (UTC)', 'text'], ['name', 'Employee', 'text'], ['item', 'Item', 'text'], ['qty', 'Qty', 'qty'], ['value', 'Value', 'money'], ['reason', 'Reason', 'text']],
                    $rows->map(fn ($r) => ['at' => substr((string) $r->occurred_at, 0, 16), 'name' => $r->bearer ?: '—', 'item' => $r->item, 'qty' => (float) $r->qty, 'value' => self::m($r->value_cents), 'reason' => $r->reason ?: '—'])->all())],
            'notes' => ['These are write-offs where the cost was put on an employee. Bills an employee will pay for are under House and staff accounts.'],
        ];
    }

    private function r_chef_production(ReportFilters $f, array $o): array
    {
        $rows = DB::table('chef_productions')->whereIn('site_id', $f->siteIds)->whereBetween('business_date', [$f->from, $f->to])->get();
        $secs = fn ($g) => $g->filter(fn ($r) => $r->cooking_at && $r->ready_at && strtotime($r->ready_at) >= strtotime($r->cooking_at))->map(fn ($r) => strtotime($r->ready_at) - strtotime($r->cooking_at));
        $avg = fn ($g) => ($s = $secs($g))->isEmpty() ? null : round($s->avg() / 60, 1);
        $by = $rows->groupBy('chef')->map(fn ($g, $n) => ['name' => $n, 'lines' => $g->count(), 'qty' => round((float) $g->sum('qty'), 3), 'avg' => $avg($g) ?? 0.0])->sortByDesc('lines')->values()->all();
        $items = $rows->groupBy(fn ($r) => $r->chef.'|'.$r->item)->map(fn ($g) => ['name' => $g[0]->chef, 'item' => $g[0]->item, 'qty' => round((float) $g->sum('qty'), 3), 'avg' => $avg($g) ?? 0.0])->sortBy([['name', 'asc'], ['item', 'asc']])->values()->all();
        $days = $this->dates($f);

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Chefs', count($by), 'int'), self::kpi('Items prepared', $rows->count(), 'int', null, 'good'), self::kpi('Average time to ready', ($a = $avg($rows)) === null ? '—' : $a.' min', 'text')],
            'charts' => [self::chart('chefs', 'bar', 'Items prepared by chef', array_column($by, 'name'), [['name' => 'Items', 'data' => array_column($by, 'lines')]], ['money' => false]), self::chart('speed', 'bar', 'Average minutes to ready', array_column($by, 'name'), [['name' => 'Minutes', 'data' => array_column($by, 'avg')]], ['money' => false]),
                self::chart('days', 'bar', 'Items prepared by day', array_map(fn ($d) => Carbon::parse($d)->format('d M'), $days), [['name' => 'Items', 'data' => array_map(fn ($d) => $rows->where('business_date', $d)->count(), $days)]], ['money' => false])],
            'tables' => [self::table('By chef', [['name', 'Chef', 'text'], ['lines', 'Items', 'int'], ['qty', 'Quantity', 'qty'], ['avg', 'Average minutes to ready', 'qty']], $by), self::table('By chef and item', [['name', 'Chef', 'text'], ['item', 'Item', 'text'], ['qty', 'Quantity', 'qty'], ['avg', 'Average minutes to ready', 'qty']], $items)],
            'notes' => ['Counted when an item is first marked ready with a chef on it. The time runs from the chef starting it.'],
        ];
    }

    private function r_cash_roll(ReportFilters $f, array $o): array
    {
        $rows = DB::table('fiscal_receipts as r')->join('sites', 'sites.id', '=', 'r.site_id')->whereIn('r.site_id', $f->siteIds)->whereBetween('r.business_date', [$f->from, $f->to])->select('sites.code', 'r.*')->orderByDesc('r.created_pos_at')->limit(3000)->get();
        $by = $rows->groupBy('status')->map->count();
        $bad = $rows->count() - (int) ($by['submitted'] ?? 0);
        $closed = $this->totals($f)['orders'];

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Receipts', $rows->count(), 'int', $closed ? self::pct($rows->count(), $closed).'% of closed orders' : null), self::kpi('Sent', (int) ($by['submitted'] ?? 0), 'int', null, 'good'), self::kpi('Waiting or failed', $bad, 'int', null, $bad > 0 ? 'warn' : 'good')],
            'charts' => $by->isEmpty() ? [] : [self::chart('status', 'doughnut', 'Receipt status', $by->keys()->map(fn ($k) => ucfirst((string) $k))->all(), [['name' => 'Receipts', 'data' => $by->values()->all()]], ['money' => false])],
            'tables' => [self::table('Fiscal receipts', [['site', 'Site', 'text'], ['at', 'Created (UTC)', 'text'], ['order', 'Order', 'text'], ['plugin', 'Fiscal service', 'text'], ['status', 'Status', 'text'], ['attempts', 'Attempts', 'int'], ['reference', 'Reference', 'text'], ['error', 'Last problem', 'text']],
                $rows->map(fn ($r) => ['site' => $r->code, 'at' => substr((string) $r->created_pos_at, 0, 16), 'order' => $r->pos_order_id ? '#'.$r->pos_order_id : '—', 'plugin' => (string) $r->plugin_id, 'status' => ucfirst($r->status), 'attempts' => (int) $r->attempts, 'reference' => (string) $r->reference, 'error' => (string) $r->error])->all())],
            'notes' => ['Shows the latest status the till reported for each receipt.'],
        ];
    }

    private function r_attendance(ReportFilters $f, array $o): array
    {
        $rows = DB::table('attendance_records as a')->join('employees as e', 'e.id', '=', 'a.employee_id')->join('sites', 'sites.id', '=', 'a.site_id')->whereIn('a.site_id', $f->siteIds)->whereNull('a.voided_at')->whereNotNull('a.clock_out_at')
            ->whereBetween('a.clock_in_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])->select('sites.code', 'e.display_name', 'a.clock_in_at', 'a.clock_out_at', 'a.is_corrected')->orderByDesc('a.clock_in_at')->limit(3000)->get();
        $hrs = fn ($r) => max(0, (strtotime($r->clock_out_at) - strtotime($r->clock_in_at)) / 3600);
        $by = $rows->groupBy('display_name')->map(fn ($g, $n) => ['name' => $n, 'shifts' => $g->count(), 'hours' => round($g->sum($hrs), 2), 'avg' => round($g->sum($hrs) / max(1, $g->count()), 2)])->sortByDesc('hours')->values()->all();
        $days = $this->dates($f);
        $daily = $rows->groupBy(fn ($r) => substr((string) $r->clock_in_at, 0, 10))->map(fn ($g) => round($g->sum($hrs), 2));

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Hours worked', round($rows->sum($hrs), 2), 'text', 'closed attendances'), self::kpi('Attendances', $rows->count(), 'int'), self::kpi('People', count($by), 'int'), self::kpi('Corrected by a manager', $rows->where('is_corrected', 1)->count(), 'int')],
            'charts' => [self::chart('who', 'bar', 'Hours by person', array_column(array_slice($by, 0, 15), 'name'), [['name' => 'Hours', 'data' => array_column(array_slice($by, 0, 15), 'hours')]], ['money' => false, 'horizontal' => true]), self::chart('day', 'bar', 'Hours by day', array_map(fn ($d) => Carbon::parse($d)->format('d M'), $days), [['name' => 'Hours', 'data' => array_map(fn ($d) => (float) ($daily[$d] ?? 0), $days)]], ['money' => false])],
            'tables' => [self::table('By employee', [['name', 'Employee', 'text'], ['shifts', 'Attendances', 'int'], ['hours', 'Hours', 'qty'], ['avg', 'Average a shift', 'qty']], $by), self::table('Closed attendances', [['site', 'Site', 'text'], ['name', 'Employee', 'text'], ['in', 'Clocked in (UTC)', 'text'], ['out', 'Clocked out (UTC)', 'text'], ['hours', 'Hours', 'qty']],
                $rows->map(fn ($r) => ['site' => $r->code, 'name' => $r->display_name, 'in' => substr((string) $r->clock_in_at, 0, 16), 'out' => substr((string) $r->clock_out_at, 0, 16), 'hours' => round($hrs($r), 2)])->all())],
            'notes' => ['Only attendances closed (clocked out) in the period are listed. Voided ones are left out.'],
        ];
    }
}
