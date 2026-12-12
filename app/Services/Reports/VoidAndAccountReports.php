<?php

namespace App\Services\Reports;

use App\Services\RecipeService;
use Illuminate\Support\Facades\DB;

/**
 * The void register and the three account statements (staff to pay, complimentary, house),
 * kept apart from ReportEngine to keep that file readable. Used inside ReportEngine.
 */
trait VoidAndAccountReports
{
    private function r_z_reports(ReportFilters $f, array $o): array
    {
        $cap = 1000;
        $q = DB::table('pos_z_reports as z')->join('sites', 'sites.id', '=', 'z.site_id')->whereIn('z.site_id', $f->siteIds)
            ->where(fn ($w) => $w->where('z.currency', $f->currency)->orWhereNull('z.currency'))->whereBetween('z.business_date', [$f->from, $f->to]);
        $n = (clone $q)->count();
        $rows = $q->select('sites.code', 'z.*')->orderByDesc('z.closed_at')->limit($cap)->get();
        $kind = fn ($m) => ['single' => 'Shift', 'till' => 'Till close', 'main' => 'Main till', 'shift' => 'Whole shift'][$m] ?? $m;
        $short = $rows->filter(fn ($r) => $r->cash_variance_cents !== null && (int) $r->cash_variance_cents < 0);

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Z reports', $n, 'int', $n > $cap ? 'first '.$cap.' listed' : null), self::kpi('With a cash shortage', $short->count(), 'int', null, $short->count() ? 'warn' : null),
                self::kpi('Cash difference', (int) $rows->sum(fn ($r) => (int) $r->cash_variance_cents), 'money')],
            'charts' => [],
            'tables' => [self::table('Z reports', [['site', 'Site', 'text'], ['closed', 'Closed (UTC)', 'text'], ['kind', 'Report', 'text'], ['register', 'Till', 'text'], ['cashier', 'Cashier', 'text'], ['closed_by', 'Closed by', 'text'],
                ['orders', 'Orders', 'int'], ['sales', 'Sales', 'money'], ['expected', 'Cash expected', 'money'], ['counted', 'Cash counted', 'money'], ['diff', 'Difference', 'money']],
                $rows->map(fn ($r) => ['site' => $r->code, 'closed' => $r->closed_at ? substr((string) $r->closed_at, 0, 16) : '—', 'kind' => $kind($r->mode), 'register' => $r->register ?: '—', 'cashier' => $r->cashier ?: '—', 'closed_by' => $r->closed_by ?: '—',
                    'orders' => (int) $r->orders, 'sales' => self::m((int) $r->sales_cents), 'expected' => self::m((int) $r->cash_expected_cents), 'counted' => self::m((int) $r->cash_counted_cents), 'diff' => self::m((int) $r->cash_variance_cents)])->all())],
            'notes' => ['Each till closing on its own sends its mini report; the main till closing the shift sends the report for the whole shift. A report is kept once, so printing it again does not add another.'],
        ];
    }

    private function r_void_register(ReportFilters $f, array $o): array
    {
        $cap = 3000;
        $q = DB::table('pos_voids as v')->join('sites', 'sites.id', '=', 'v.site_id')->whereIn('v.site_id', $f->siteIds)
            ->where(fn ($w) => $w->where('v.currency', $f->currency)->orWhereNull('v.currency'))->whereBetween('v.business_date', [$f->from, $f->to]);
        $n = (clone $q)->count();
        $rows = $q->select('sites.code', 'v.*')->orderByDesc('v.voided_at')->limit($cap)->get();
        $recipes = app(RecipeService::class);
        $costOf = function ($r) use ($recipes) {
            if (! $r->writes_off || ! $r->sku) {
                return 0;
            }
            $d = $recipes->deriveAt((int) $r->site_id, (string) $r->sku, null, (string) $r->business_date);

            return (int) round(((float) ($d['cost'] ?? 0)) * (float) $r->qty);
        };
        $costs = $rows->map($costOf);
        $value = (int) $rows->sum('value_cents');
        $wo = $rows->where('writes_off', true);
        $byReason = $rows->groupBy(fn ($r) => $r->reason ?: 'No reason')->map(fn ($g, $k) => ['name' => $k, 'lines' => $g->count(), 'value' => self::m((int) $g->sum('value_cents'))])->sortByDesc('value')->values()->all();
        $byWho = $rows->groupBy(fn ($r) => $r->voided_by ?: 'Unknown')->map(fn ($g, $k) => ['name' => $k, 'lines' => $g->count(), 'value' => self::m((int) $g->sum('value_cents')), 'written' => $g->where('writes_off', true)->count()])->sortByDesc('value')->values()->all();

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Voids', $n, 'int', $n > $cap ? 'first '.$cap.' listed' : null), self::kpi('Value voided', $value, 'money', 'at menu price', $value > 0 ? 'warn' : null), self::kpi('Written off from stock', $wo->count(), 'int'), self::kpi('Cost of stock written off', (int) $costs->sum(), 'money', 'recipe cost')],
            'charts' => [self::chart('reason', 'doughnut', 'Value by reason', array_column(array_slice($byReason, 0, 10), 'name'), [['name' => 'Value', 'data' => array_column(array_slice($byReason, 0, 10), 'value')]])],
            'tables' => [
                self::table('By reason', [['name', 'Reason', 'text'], ['lines', 'Voids', 'int'], ['value', 'Value', 'money']], $byReason),
                self::table('By who voided', [['name', 'Voided by', 'text'], ['lines', 'Voids', 'int'], ['written', 'Written off', 'int'], ['value', 'Value', 'money']], $byWho),
                self::table('Every void', [['site', 'Site', 'text'], ['what', 'What', 'text'], ['order', 'Order', 'text'], ['item', 'Item', 'text'], ['qty', 'Qty', 'qty'], ['value', 'Value', 'money'], ['posted_by', 'Posted by', 'text'], ['posted_at', 'Time posted (UTC)', 'text'],
                    ['voided_by', 'Voided by', 'text'], ['auth', 'Authorised by', 'text'], ['voided_at', 'Time voided (UTC)', 'text'], ['reason', 'Reason', 'text'], ['comment', 'Comment', 'text'], ['wo', 'Written off from stock', 'text'], ['effect', 'Stock effect', 'text'],
                    ['cost', 'Cost of stock', 'money'], ['bearer', 'Cost put on', 'text']],
                    $rows->values()->map(fn ($r, $i) => ['site' => $r->code, 'what' => $r->scope === 'order' ? 'Whole order' : 'Item', 'order' => $r->pos_order_id ? '#'.$r->pos_order_id : '—', 'item' => $r->item, 'qty' => (float) $r->qty, 'value' => self::m((int) $r->value_cents),
                        'posted_by' => $r->posted_by ?: '—', 'posted_at' => $r->posted_at ? substr((string) $r->posted_at, 0, 16) : '—', 'voided_by' => $r->voided_by ?: '—', 'auth' => $r->authorized_by ?: '—', 'voided_at' => substr((string) $r->voided_at, 0, 16),
                        'reason' => $r->reason ?: '—', 'comment' => $r->comment ?: '—', 'wo' => $r->writes_off ? 'Yes' : 'No', 'effect' => $r->stock_effect ?: '—', 'cost' => self::m((int) $costs[$i]),
                        'bearer' => $r->writes_off ? (($r->bearer_type === 'house' ? 'House' : ucfirst($r->bearer_type)).($r->bearer ? ': '.$r->bearer : '')) : '—'])->all()),
            ],
            'notes' => ['A void on an item that was already sent to the kitchen is recorded here. Items removed before sending are not voids. Cost is the recipe cost at the time, only for lines that wrote stock off.'],
        ];
    }

    /**
     * Opening, charged, repaid and closing per account for one kind of account.
     *
     * @param  string  $kind  staff | complimentary | other
     */
    private function statement(ReportFilters $f, string $kind): array
    {
        $base = fn () => DB::table('house_entries as h')->join('sites', 'sites.id', '=', 'h.site_id')->whereIn('h.site_id', $f->siteIds)->where('sites.currency', $f->currency)
            ->when($kind === 'other', fn ($q) => $q->where(fn ($w) => $w->whereNull('h.kind')->orWhereNotIn('h.kind', ['staff', 'complimentary'])), fn ($q) => $q->where('h.kind', $kind));
        $from = $f->from.' 00:00:00';
        $to = $f->to.' 23:59:59';
        $key = fn ($r) => $r->account_name ?: ($r->employee ?: 'Unnamed');
        $signed = fn ($r) => $r->type === 'charge' ? (int) $r->amount_cents : -(int) $r->amount_cents;
        $before = $base()->where('h.occurred_at', '<', $from)->select('h.*')->get();
        $period = $base()->whereBetween('h.occurred_at', [$from, $to])->select('sites.code', 'h.*')->orderBy('h.occurred_at')->limit(4000)->get();
        $names = $before->map($key)->merge($period->map($key))->unique()->sort()->values();
        $accounts = $names->map(function ($n) use ($before, $period, $key, $signed) {
            $open = (int) $before->filter(fn ($r) => $key($r) === $n)->sum($signed);
            $p = $period->filter(fn ($r) => $key($r) === $n);
            $ch = (int) $p->where('type', 'charge')->sum('amount_cents');
            $rp = (int) $p->where('type', 'repayment')->sum('amount_cents');

            return ['name' => $n, 'open' => self::m($open), 'charged' => self::m($ch), 'repaid' => self::m($rp), 'close' => self::m($open + $ch - $rp), '_close' => $open + $ch - $rp];
        });
        $run = [];
        $entries = $period->map(function ($r) use ($key, $signed, &$run, $before) {
            $n = $key($r);
            $run[$n] = ($run[$n] ?? (int) $before->filter(fn ($b) => $key($b) === $n)->sum($signed)) + $signed($r);

            return ['site' => $r->code, 'at' => substr((string) $r->occurred_at, 0, 16), 'name' => $n, 'type' => ucfirst($r->type), 'amount' => self::m((int) $r->amount_cents), 'order' => $r->pos_order_id ? '#'.$r->pos_order_id : '—', 'note' => $r->note ?: '—', 'balance' => self::m($run[$n])];
        });
        $tot = ['name' => 'Total', 'open' => round($accounts->sum('open'), 2), 'charged' => round($accounts->sum('charged'), 2), 'repaid' => round($accounts->sum('repaid'), 2), 'close' => round($accounts->sum('close'), 2)];

        return ['accounts' => $accounts->map(fn ($a) => array_diff_key($a, ['_close' => 1]))->all(), 'totals' => $tot, 'entries' => $entries->reverse()->values()->all(), 'period' => $period, 'owing' => (int) $accounts->sum('_close'), 'charged' => (int) $period->where('type', 'charge')->sum('amount_cents'), 'repaid' => (int) $period->where('type', 'repayment')->sum('amount_cents')];
    }

    private function statementTables(array $s, string $who): array
    {
        return [
            self::table('Statement by '.$who, [['name', ucfirst($who), 'text'], ['open', 'Opening', 'money'], ['charged', 'Charged', 'money'], ['repaid', 'Repaid', 'money'], ['close', 'Closing', 'money']], $s['accounts'], $s['totals']),
            self::table('Every entry', [['site', 'Site', 'text'], ['at', 'When (UTC)', 'text'], ['name', ucfirst($who), 'text'], ['type', 'Type', 'text'], ['amount', 'Amount', 'money'], ['order', 'Order', 'text'], ['note', 'Note', 'text'], ['balance', 'Balance after', 'money']], $s['entries']),
        ];
    }

    private function statementKpis(array $s): array
    {
        return [self::kpi('Opening', (int) round($s['totals']['open'] * 100), 'money'), self::kpi('Charged', $s['charged'], 'money'), self::kpi('Repaid', $s['repaid'], 'money'), self::kpi('Closing', $s['owing'], 'money', null, $s['owing'] > 0 ? 'warn' : 'good')];
    }

    /** Orders in this list, with waiter and the items written off against them. */
    private function orderItems(ReportFilters $f, array $orderIds, ?string $source): array
    {
        if ($orderIds === []) {
            return [];
        }

        return DB::table('pos_write_offs')->whereIn('site_id', $f->siteIds)->whereIn('pos_order_id', $orderIds)->when($source, fn ($q) => $q->where('source', $source))->get()->groupBy('pos_order_id')
            ->map(fn ($g) => $g->map(fn ($r) => rtrim(rtrim(number_format((float) $r->qty, 3), '0'), '.').' × '.$r->item)->implode(', '))->all();
    }

    private function r_staff_to_pay(ReportFilters $f, array $o): array
    {
        $s = $this->statement($f, 'staff');
        $costs = $this->writeOffs($f)->where('bearer_type', 'employee')->get();
        $byEmp = $costs->groupBy(fn ($r) => $r->bearer ?: 'Unnamed')->map(fn ($g, $n) => ['name' => $n, 'lines' => $g->count(), 'value' => self::m((int) $g->sum('value_cents'))])->sortByDesc('value')->values()->all();

        return [
            'empty' => $s['period']->isEmpty() && $s['accounts'] === [] && $costs->isEmpty(),
            'kpis' => $this->statementKpis($s),
            'tables' => array_merge($this->statementTables($s, 'employee'), [self::table('Cost put on employees by write-off', [['name', 'Employee', 'text'], ['lines', 'Lines', 'int'], ['value', 'Value', 'money']], $byEmp)]),
            'notes' => ['Closing is what the employee still owes at the end of the period. Opening is the balance before it.'],
        ];
    }

    private function r_complimentary_detail(ReportFilters $f, array $o): array
    {
        $s = $this->statement($f, 'complimentary');
        $given = $this->writeOffs($f)->where('source', 'complimentary')->orderByDesc('pos_write_offs.occurred_at')->limit(3000)->get();

        return [
            'empty' => $s['period']->isEmpty() && $given->isEmpty(),
            'kpis' => array_merge($this->statementKpis($s), [self::kpi('Items given away', (int) $given->sum('value_cents'), 'money', 'at menu price')]),
            'tables' => array_merge($this->statementTables($s, 'account'), [self::table('Items given away', [['at', 'When (UTC)', 'text'], ['item', 'Item', 'text'], ['qty', 'Qty', 'qty'], ['value', 'Value', 'money'], ['order', 'Order', 'text'], ['by', 'By', 'text'], ['reason', 'Reason', 'text']],
                $given->map(fn ($r) => ['at' => substr((string) $r->occurred_at, 0, 16), 'item' => $r->item, 'qty' => (float) $r->qty, 'value' => self::m((int) $r->value_cents), 'order' => $r->pos_order_id ? '#'.$r->pos_order_id : '—', 'by' => $r->by ?: '—', 'reason' => $r->reason ?: '—'])->all())]),
            'notes' => ['Complimentary accounts are charged for what is given away, and settled or written off by the house.'],
        ];
    }

    private function r_house_accounts_detail(ReportFilters $f, array $o): array
    {
        $s = $this->statement($f, 'other');
        $ids = $s['period']->pluck('pos_order_id')->filter()->unique()->values()->all();
        $items = $this->orderItems($f, $ids, null);
        $waiters = $ids === [] ? [] : DB::table('sales')->whereIn('site_id', $f->siteIds)->whereIn('pos_order_id', $ids)->pluck('waiter', 'pos_order_id')->all();
        $tables = $this->statementTables($s, 'account');
        $tables[1]['columns'][] = ['key' => 'waiter', 'label' => 'Waiter', 'type' => 'text'];
        $tables[1]['columns'][] = ['key' => 'items', 'label' => 'Written-off items', 'type' => 'text'];
        $orderOf = $s['period']->values();
        $tables[1]['rows'] = array_values(array_map(function ($row, $i) use ($orderOf, $items, $waiters) {
            $oid = $orderOf->reverse()->values()[$i]->pos_order_id ?? null;

            return $row + ['waiter' => $oid ? ($waiters[$oid] ?? '—') : '—', 'items' => $oid ? ($items[$oid] ?? '—') : '—'];
        }, $tables[1]['rows'], array_keys($tables[1]['rows'])));

        return [
            'empty' => $s['period']->isEmpty() && $s['accounts'] === [],
            'kpis' => $this->statementKpis($s),
            'tables' => $tables,
            'notes' => ['House and other accounts, apart from staff and complimentary accounts, which have their own statements.'],
        ];
    }
}
