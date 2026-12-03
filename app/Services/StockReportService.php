<?php

namespace App\Services;

use App\Models\SavedReport;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\StockLevel;
use App\Models\StockLedger;
use App\Models\Storage;
use App\Models\User;
use App\Support\ApiError;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock and purchasing reports. Each one returns the same shape so one screen, one CSV and the report builder can all use it:
 *   ['columns' => [key => [label, kind]], 'rows' => [[key => value]], 'note' => string]
 * kind is text | qty | money (cents) | pct | date. Everything is limited to the sites the user can see.
 */
class StockReportService
{
    public const TYPES = [
        'stock_balance' => ['Stock balance', 'What is on hand in each storage, its value, minimum and maximum levels, and what needs attention.', ['site', 'storage', 'only_problems']],
        'turnover' => ['Turnover balance sheet', 'For each item: stock at the start, what came in and went out by kind, and stock at the end, with values at the cost the movements were booked at.', ['site', 'storage', 'from', 'to']],
        'movements' => ['Inventory movement', 'Every stock movement in the period, newest first (up to 500).', ['site', 'storage', 'item', 'move_type', 'from', 'to']],
        'cost_change' => ['Cost changes', 'Items whose purchase cost moved in the period: first, last, lowest and highest cost, and the change.', ['site', 'from', 'to']],
        'abc_xyz' => ['ABC / XYZ analysis', 'Items ranked by the value they use (A = the top 80%, B = the next 15%, C = the rest) and how steadily they are used per day, week or month (X steady, Y variable, Z erratic). The A/B cut-offs, the variation limits, the interval and what to rank by can be changed; the matrix counts the items in each class.', ['site', 'from', 'to', 'abcxyz']],
        'unsaleable' => ['Unsaleable items', 'Stock on hand that has not been used (sold through recipes, made into something, wasted) for a number of days, and the money tied up in it.', ['site', 'days']],
        'purchase_discrepancies' => ['Purchasing discrepancies', 'Orders where what was delivered, invoiced or priced does not match what was ordered.', ['site', 'from', 'to']],
        'supplier_rating' => ['Supplier rating', 'Each supplier: orders placed, orders delivered and their value, orders that were late, orders delivered short, and the share delivered on time.', ['site', 'from', 'to']],
        'cost_methods' => ['Cost method comparison', 'The same stock movements costed three ways: moving weighted average (the books), FIFO and LIFO. For each item, the cost of what was used in the period and the value of what is left. FIFO and LIFO are worked out from the movements and do not change the books.', ['site', 'storage', 'from', 'to']],
        'food_cost' => ['Food cost', 'For what was sold in the period: sales, the recipe cost of those portions, food cost % and margin, by menu item. Choose the cost method the recipe costs are worked out on.', ['site', 'from', 'to', 'method']],
        'consumption' => ['Consumption analysis', 'Per stock item: what the recipes say sales used, what the stock counts say was used, and the difference in quantity and in money. Waste and production use are shown alongside.', ['site', 'from', 'to', 'method']],
        'purchase_prices' => ['Purchase prices', 'What each supplier charged for each item in the period: lowest, highest, average and latest price, quantity and spend.', ['site', 'from', 'to']],
        'supplier_discounts' => ['Supplier discounts', 'One-off discounts taken on purchases received in the period: the standard price, what was actually paid per unit, the discount and its share of the gross value. Item master prices are not changed by them.', ['site', 'from', 'to']],
        'supplier_allowances' => ['Supplier allowances and credits', 'Invoice-level adjustments in the period: discounts, self-pickup freight credits, rebates and delivery allowances, with their approval status and how they were treated.', ['site', 'from', 'to']],
    ] + MenuCostReportService::TYPES;

    public const MOVE_TYPES = [
        'receipt' => 'Goods received', 'production' => 'Produced', 'production_use' => 'Used in production', 'production_void' => 'Production voided', 'transfer_in' => 'Transfer in', 'transfer_out' => 'Transfer out', 'issue_expense' => 'Expensed on issue',
        'waste' => 'Waste and write-offs', 'write_off_void' => 'Write-off voided', 'return_out' => 'Returned to supplier', 'return_void' => 'Return voided', 'substitution' => 'Used as replacement',
        'count' => 'Stock count', 'adjustment' => 'Adjustment', 'revaluation' => 'Revaluation (value only)',
    ];

    private const CONSUMPTION = ['production_use', 'waste', 'substitution'];

    // ------------------------------------------------------------ plumbing

    /** @return list<int>|null site ids to look at (null = every site) */
    private function sites(User $u, array $p): ?array
    {
        $ids = $u->siteIds();
        $one = isset($p['site']) && $p['site'] !== '' ? (int) $p['site'] : null;
        if ($one) {
            if (! $u->canSeeSite($one)) {
                throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            }

            return [$one];
        }

        return $ids;
    }

    private function date(array $p, string $key, string $default): string
    {
        $v = (string) ($p[$key] ?? '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : $default;
    }

    private function range(array $p): array
    {
        $from = $this->date($p, 'from', now()->subDays(29)->toDateString());
        $to = $this->date($p, 'to', now()->toDateString());
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => 'The start date is after the end date.']);
        }

        return [$from, $to];
    }

    private function items(): \Illuminate\Support\Collection
    {
        return StockItem::all()->keyBy('id');
    }

    private function siteLabel(): array
    {
        return \App\Models\Site::pluck('code', 'id')->all();
    }

    private function ledger(?array $sites, ?int $storageId = null)
    {
        return StockLedger::query()->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->when($storageId, fn ($q) => $q->where('storage_id', $storageId));
    }

    private function storageParam(array $p, ?array $sites): ?int
    {
        $id = isset($p['storage']) && $p['storage'] !== '' ? (int) $p['storage'] : null;
        if ($id && ! Storage::where('id', $id)->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->exists()) {
            throw new ApiError('That storage is not available to you.', 'FORBIDDEN', 403);
        }

        return $id;
    }

    // ------------------------------------------------------------ entry points

    /** @return array{columns: array<string, array{0: string, 1: string}>, rows: list<array<string, mixed>>, note: string} */
    public function run(User $u, string $type, array $p = []): array
    {
        if (! isset(self::TYPES[$type])) {
            throw new ApiError('Unknown report.', 'NOT_FOUND', 404);
        }
        if (! $u->allows('purchasing.view')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }

        if (isset(MenuCostReportService::TYPES[$type])) {
            return app(MenuCostReportService::class)->run($u, $type, $p);
        }

        return $this->{lcfirst(str_replace('_', '', ucwords($type, '_')))}($u, $p);
    }

    /** Keep chosen columns (in the order given), sort, and cap. */
    public function shape(array $res, ?array $columns, ?string $sortCol, string $sortDir = 'asc'): array
    {
        $rows = $res['rows'];
        if ($sortCol && isset($res['columns'][$sortCol])) {
            usort($rows, fn ($a, $b) => ($sortDir === 'desc' ? -1 : 1) * ($a[$sortCol] <=> $b[$sortCol]));
        }
        if ($columns) {
            $keep = array_values(array_intersect($columns, array_keys($res['columns'])));
            if ($keep) {
                $res['columns'] = array_intersect_key(array_replace(array_flip($keep), $res['columns']), array_flip($keep));
                $rows = array_map(fn ($r) => array_intersect_key($r, array_flip($keep)), $rows);
            }
        }
        $res['rows'] = $rows;

        return $res;
    }

    public function csv(array $res): string
    {
        $f = fopen('php://temp', 'r+');
        fputcsv($f, array_map(fn ($c) => $c[0], array_values($res['columns'])));
        foreach ($res['rows'] as $r) {
            fputcsv($f, array_map(function ($k) use ($r, $res) {
                $v = $r[$k] ?? '';
                $kind = $res['columns'][$k][1];

                return match (true) {
                    $v === null || $v === '' => '',
                    $kind === 'money' => number_format($v / 100, 2, '.', ''),
                    $kind === 'qty', $kind === 'pct' => (string) round((float) $v, 3),
                    default => preg_match('/^[=+\-@]/', (string) $v) ? "'".$v : (string) $v,   // stop spreadsheets running a cell as a formula
                };
            }, array_keys($res['columns'])));
        }
        rewind($f);

        return stream_get_contents($f);
    }

    // ------------------------------------------------------------ saved reports

    public function save(User $by, ?SavedReport $s, string $name, string $type, array $params, ?array $columns, ?string $sortCol, string $sortDir, bool $shared): SavedReport
    {
        if (! $by->allows('purchasing.view')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => 'Name the report (up to 80 characters).']);
        }
        isset(self::TYPES[$type]) || throw ValidationException::withMessages(['type' => 'Choose a report.']);
        if ($s && $s->user_id !== $by->id) {
            throw new ApiError('Only its owner can change a saved report.', 'FORBIDDEN', 403);
        }
        $allowed = self::TYPES[$type][2];
        $clean = [];
        foreach ($params as $k => $v) {
            if (in_array($k, $allowed, true) && ! in_array($k, ['from', 'to'], true) && $v !== null && $v !== '') {
                $clean[$k] = is_scalar($v) ? (string) $v : null;
            }
        }
        if (isset($clean['site']) && ! $by->canSeeSite((int) $clean['site'])) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        $cols = $columns ? array_values(array_filter($columns, fn ($c) => is_string($c) && preg_match('/^[a-z_]{1,40}$/', $c))) : null;
        $sortDir = $sortDir === 'desc' ? 'desc' : 'asc';
        $data = ['name' => $name, 'type' => $type, 'params' => $clean ?: null, 'columns' => $cols ?: null, 'sort_col' => $sortCol ?: null, 'sort_dir' => $sortDir, 'shared' => $shared];
        $s = $s ? tap($s)->update($data) : SavedReport::create($data + ['user_id' => $by->id]);
        Audit::record('stock_report.save', 'saved_report', $s->id, null, $data);

        return $s;
    }

    public function visibleSaved(User $u)
    {
        return SavedReport::where(fn ($q) => $q->where('user_id', $u->id)->orWhere('shared', true))->orderBy('name')->get();
    }

    public function delete(User $by, SavedReport $s): void
    {
        if ($s->user_id !== $by->id && ! $by->allows('*')) {
            throw new ApiError('Only its owner can delete a saved report.', 'FORBIDDEN', 403);
        }
        Audit::record('stock_report.delete', 'saved_report', $s->id, ['name' => $s->name], null);
        $s->delete();
    }

    public function runSaved(User $u, SavedReport $s, array $dates = []): array
    {
        if ($s->user_id !== $u->id && ! $s->shared) {
            throw new ApiError('That report is not shared with you.', 'FORBIDDEN', 403);
        }
        $res = $this->run($u, $s->type, ($s->params ?? []) + $dates);

        return $this->shape($res, $s->columns, $s->sort_col, $s->sort_dir);
    }

    // ------------------------------------------------------------ the reports

    private function stockBalance(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        $storageId = $this->storageParam($p, $sites);
        $storages = Storage::when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->when($storageId, fn ($q) => $q->where('id', $storageId))->get()->keyBy('id');
        $codes = $this->siteLabel();
        $items = $this->items();
        $groups = \App\Models\StockGroup::pluck('name', 'id');
        $bal = StockBalance::whereIn('storage_id', $storages->keys())->get()->keyBy(fn ($b) => $b->storage_id.'|'.$b->stock_item_id);
        $lvl = StockLevel::whereIn('storage_id', $storages->keys())->get()->keyBy(fn ($l) => $l->storage_id.'|'.$l->stock_item_id);
        $lastIn = StockLedger::whereIn('storage_id', $storages->keys())->whereIn('type', ['receipt', 'production', 'transfer_in', 'return_void'])->groupBy('storage_id', 'stock_item_id')
            ->selectRaw('storage_id, stock_item_id, max(created_at) as t')->get()->keyBy(fn ($r) => $r->storage_id.'|'.$r->stock_item_id);
        $only = filter_var($p['only_problems'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $rows = [];
        foreach ($bal->keys()->merge($lvl->keys())->unique() as $k) {
            [$sid, $iid] = array_map('intval', explode('|', $k));
            $i = $items[$iid] ?? null;
            $st = $storages[$sid] ?? null;
            if (! $i || ! $st) {
                continue;
            }
            $b = $bal[$k] ?? null;
            $l = $lvl[$k] ?? null;
            $q = round((float) ($b->qty ?? 0), 3);
            $cost = $b ? (float) $b->avg_cost : 0.0;
            $status = 'OK';
            if ($q < -0.0005) {
                $status = 'Negative';
            } elseif ($l && $l->min_qty !== null && $q < (float) $l->min_qty) {
                $status = 'Below minimum';
            } elseif ($l && $l->max_qty !== null && $q > (float) $l->max_qty) {
                $status = 'Above maximum';
            } elseif ($i->shelf_life_hours && $q > 0 && isset($lastIn[$k]) && Carbon::parse($lastIn[$k]->t)->addHours((int) $i->shelf_life_hours)->isPast()) {
                $status = 'Past storage life';
            }
            if ($only && $status === 'OK') {
                continue;
            }
            $rows[] = ['storage' => ($codes[$st->site_id] ?? '').' · '.$st->name, 'code' => $i->code, 'item' => $i->name, 'group' => $groups[$i->stock_group_id] ?? '', 'unit' => $i->unit, 'qty' => $q, 'cost' => $cost, 'value' => $q * $cost,
                'min' => $l?->min_qty === null ? null : (float) $l->min_qty, 'max' => $l?->max_qty === null ? null : (float) $l->max_qty, 'status' => $status];
        }
        usort($rows, fn ($a, $b) => [$a['storage'], $a['item']] <=> [$b['storage'], $b['item']]);

        return ['columns' => ['storage' => ['Storage', 'text'], 'code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'group' => ['Group', 'text'], 'unit' => ['Unit', 'text'], 'qty' => ['On hand', 'qty'], 'cost' => ['Unit cost', 'money'],
            'value' => ['Value', 'money'], 'min' => ['Minimum', 'qty'], 'max' => ['Maximum', 'qty'], 'status' => ['Status', 'text']], 'rows' => $rows,
            'note' => '"Past storage life" compares the last receipt, production or transfer in with the item\'s storage life; it does not track batches.'];
    }

    private function turnover(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        $storageId = $this->storageParam($p, $sites);
        [$from, $to] = $this->range($p);
        $items = $this->items();
        $val = 'sum(qty * coalesce(unit_cost_cents, 0) + coalesce(value_delta_cents, 0))';
        $open = $this->ledger($sites, $storageId)->where('created_at', '<', $from.' 00:00:00')->groupBy('stock_item_id')->selectRaw("stock_item_id, sum(qty) as q, $val as v")->get()->keyBy('stock_item_id');
        $mov = $this->ledger($sites, $storageId)->where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59')->groupBy('stock_item_id', 'type')
            ->selectRaw("stock_item_id, type, sum(qty) as q, $val as v")->get()->groupBy('stock_item_id');
        $cat = ['receipt' => 'received', 'production' => 'produced', 'transfer_in' => 'transfer_in', 'production_use' => 'used', 'waste' => 'waste', 'return_out' => 'returned', 'transfer_out' => 'transfer_out', 'issue_expense' => 'used', 'count' => 'adjust', 'adjustment' => 'adjust'];
        $rows = [];
        foreach ($open->keys()->merge($mov->keys())->unique() as $id) {
            $i = $items[$id] ?? null;
            if (! $i) {
                continue;
            }
            $r = ['code' => $i->code, 'item' => $i->name, 'unit' => $i->unit, 'open_qty' => round((float) ($open[$id]->q ?? 0), 3), 'open_value' => (float) ($open[$id]->v ?? 0), 'received' => 0.0, 'produced' => 0.0, 'transfer_in' => 0.0, 'used' => 0.0,
                'waste' => 0.0, 'returned' => 0.0, 'transfer_out' => 0.0, 'adjust' => 0.0, 'other' => 0.0];
            $q = $r['open_qty'];
            $v = $r['open_value'];
            foreach ($mov[$id] ?? [] as $m) {
                $col = $cat[$m->type] ?? 'other';
                $r[$col] += (float) $m->q;
                $q += (float) $m->q;
                $v += (float) $m->v;
            }
            $r['close_qty'] = round($q, 3);
            $r['close_value'] = $v;
            foreach (['received', 'produced', 'transfer_in', 'used', 'waste', 'returned', 'transfer_out', 'adjust', 'other'] as $c) {
                $r[$c] = round($r[$c], 3);
            }
            if ($r['open_qty'] == 0.0 && $r['close_qty'] == 0.0 && ! array_filter(array_intersect_key($r, array_flip(['received', 'produced', 'transfer_in', 'used', 'waste', 'returned', 'transfer_out', 'adjust', 'other'])))) {
                continue;
            }
            $rows[] = $r;
        }
        usort($rows, fn ($a, $b) => $a['item'] <=> $b['item']);

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'open_qty' => ['Opening', 'qty'], 'open_value' => ['Opening value', 'money'], 'received' => ['Received', 'qty'], 'produced' => ['Produced', 'qty'],
            'transfer_in' => ['Transfers in', 'qty'], 'used' => ['Used in production', 'qty'], 'waste' => ['Waste and write-offs', 'qty'], 'returned' => ['Returned to supplier', 'qty'], 'transfer_out' => ['Transfers out', 'qty'],
            'adjust' => ['Counts and adjustments', 'qty'], 'other' => ['Other', 'qty'], 'close_qty' => ['Closing', 'qty'], 'close_value' => ['Closing value', 'money']], 'rows' => $rows,
            'note' => 'Outgoing quantities are negative. Values are at the cost each movement was booked at, plus revaluations (landed costs); sales do not move stock, so what recipes used is in the Usage report.'];
    }

    private function movements(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        $storageId = $this->storageParam($p, $sites);
        [$from, $to] = $this->range($p);
        $q = $this->ledger($sites, $storageId)->where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59')
            ->when(! empty($p['item']), fn ($w) => $w->where('stock_item_id', (int) $p['item']))->when(! empty($p['move_type']) && isset(self::MOVE_TYPES[$p['move_type']]), fn ($w) => $w->where('type', $p['move_type']));
        $items = $this->items();
        $codes = $this->siteLabel();
        $sn = Storage::pluck('name', 'id');
        $rows = $q->orderByDesc('id')->limit(500)->get()->map(fn ($l) => ['when' => $l->created_at->format('Y-m-d H:i'), 'site' => $codes[$l->site_id] ?? '', 'storage' => $sn[$l->storage_id] ?? '', 'item' => ($items[$l->stock_item_id]->name ?? '?'),
            'type' => self::MOVE_TYPES[$l->type] ?? $l->type, 'qty' => (float) $l->qty, 'cost' => $l->unit_cost_cents === null ? null : (float) $l->unit_cost_cents,
            'value' => $l->type === 'revaluation' ? (float) $l->value_delta_cents : (float) $l->qty * (float) ($l->unit_cost_cents ?? 0), 'reason' => (string) $l->reason, 'ref' => $l->ref_type ? $l->ref_type.' #'.$l->ref_id : ''])->all();

        return ['columns' => ['when' => ['When', 'text'], 'site' => ['Site', 'text'], 'storage' => ['Storage', 'text'], 'item' => ['Item', 'text'], 'type' => ['Kind', 'text'], 'qty' => ['Quantity', 'qty'], 'cost' => ['Unit cost', 'money'],
            'value' => ['Value', 'money'], 'reason' => ['Reason', 'text'], 'ref' => ['Document', 'text']], 'rows' => $rows, 'note' => count($rows) >= 500 ? 'Showing the newest 500 movements; narrow the dates or pick an item.' : ''];
    }

    private function costChange(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        [$from, $to] = $this->range($p);
        $items = $this->items();
        $rec = $this->ledger($sites)->where('type', 'receipt')->whereNotNull('unit_cost_cents')->where('qty', '>', 0);
        $in = (clone $rec)->where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59')->orderBy('id')->get(['stock_item_id', 'unit_cost_cents'])->groupBy('stock_item_id');
        $before = (clone $rec)->where('created_at', '<', $from.' 00:00:00')->orderBy('id')->get(['stock_item_id', 'unit_cost_cents'])->groupBy('stock_item_id')->map(fn ($g) => (float) $g->last()->unit_cost_cents);
        $rows = [];
        foreach ($in as $id => $g) {
            $i = $items[$id] ?? null;
            $c = $g->pluck('unit_cost_cents')->map(fn ($x) => (float) $x);
            $first = $c->first();
            $last = $c->last();
            $base = $before[$id] ?? $first;
            if ($c->min() == $c->max() && $base == $last) {
                continue;   // did not move
            }
            $rows[] = ['code' => $i?->code, 'item' => $i?->name, 'unit' => $i?->unit, 'before' => $before[$id] ?? null, 'first' => $first, 'low' => $c->min(), 'high' => $c->max(), 'last' => $last, 'receipts' => $c->count(), 'change' => $base > 0 ? round(($last - $base) / $base * 100, 1) : null];
        }
        usort($rows, fn ($a, $b) => abs($b['change'] ?? 0) <=> abs($a['change'] ?? 0));

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'before' => ['Cost before the period', 'money'], 'first' => ['First in period', 'money'], 'low' => ['Lowest', 'money'], 'high' => ['Highest', 'money'],
            'last' => ['Latest', 'money'], 'receipts' => ['Receipts', 'qty'], 'change' => ['Change %', 'pct']], 'rows' => $rows, 'note' => 'Change compares the latest cost with the cost before the period (or the first receipt when there was none). Landed costs are not part of the receipt cost.'];
    }

    private function abcXyz(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        [$from, $to] = $this->range($p);
        $interval = in_array($p['interval'] ?? 'week', ['day', 'week', 'month'], true) ? ($p['interval'] ?? 'week') : 'week';
        $aCut = max(1.0, min(99.0, (float) (($p['a_cut'] ?? '') !== '' ? $p['a_cut'] : 80)));
        $bCut = max($aCut + 1, min(100.0, (float) (($p['b_cut'] ?? '') !== '' ? $p['b_cut'] : 95)));
        $xCv = max(0.0, (float) (($p['x_cv'] ?? '') !== '' ? $p['x_cv'] : 50)) / 100;     // the limits are typed as percentages
        $yCv = max($xCv, (float) (($p['y_cv'] ?? '') !== '' ? $p['y_cv'] : 100) / 100);
        $byQty = ($p['basis'] ?? 'value') === 'qty';
        $start = Carbon::parse($from)->startOfDay();
        $days = max(1, (int) $start->diffInDays(Carbon::parse($to)->startOfDay()) + 1);
        $buckets = match ($interval) { 'day' => $days, 'month' => max(1, (int) $start->copy()->startOfMonth()->diffInMonths(Carbon::parse($to)->startOfMonth()) + 1), default => (int) ceil($days / 7) };
        $bucket = fn (string $d) => min($buckets - 1, match ($interval) {
            'day' => (int) $start->diffInDays(Carbon::parse($d)->startOfDay()),
            'month' => (int) $start->copy()->startOfMonth()->diffInMonths(Carbon::parse($d)->startOfMonth()),
            default => intdiv((int) $start->diffInDays(Carbon::parse($d)->startOfDay()), 7),
        });
        $use = [];   // item => bucket => qty
        foreach (app(RecipeService::class)->theoreticalDaily($u, $from, $to, isset($p['site']) && $p['site'] !== '' ? (int) $p['site'] : null) as $id => $byDay) {
            foreach ($byDay as $d => $q) {
                $use[$id][$bucket($d)] = ($use[$id][$bucket($d)] ?? 0) + $q;
            }
        }
        $led = $this->ledger($sites)->whereIn('type', self::CONSUMPTION)->where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59')->get(['stock_item_id', 'qty', 'created_at']);
        foreach ($led as $l) {
            $w = $bucket($l->created_at->toDateString());
            $use[$l->stock_item_id][$w] = ($use[$l->stock_item_id][$w] ?? 0) + abs((float) $l->qty);
        }
        $items = $this->items();
        $recipes = app(RecipeService::class);
        $rows = [];
        foreach ($use as $id => $byBucket) {
            $i = $items[$id] ?? null;
            if (! $i) {
                continue;
            }
            $series = [];
            for ($w = 0; $w < $buckets; $w++) {
                $series[] = (float) ($byBucket[$w] ?? 0);
            }
            $total = array_sum($series);
            $active = count(array_filter($series, fn ($x) => $x > 0));
            $mean = $total / $buckets;
            $sd = sqrt(array_sum(array_map(fn ($x) => ($x - $mean) ** 2, $series)) / $buckets);
            $cv = $mean > 0 ? $sd / $mean : 0;
            // With fewer than three intervals, or no use at all, a variation figure says nothing: say so instead of a letter.
            $enough = $buckets >= 3 && $total > 0;
            $rows[] = ['code' => $i->code, 'item' => $i->name, 'unit' => $i->unit, 'qty' => round($total, 3), 'value' => $total * ($recipes->unitCost($i) ?? 0), 'cv' => round($cv, 2), 'cover' => $active.' of '.$buckets,
                'xyz' => ! $enough ? '–' : ($cv <= $xCv ? 'X' : ($cv <= $yCv ? 'Y' : 'Z'))];
        }
        $key = $byQty ? 'qty' : 'value';
        usort($rows, fn ($a, $b) => $b[$key] <=> $a[$key]);
        $sum = array_sum(array_column($rows, $key));
        $cum = 0.0;
        $matrix = [];
        foreach ($rows as &$r) {
            $share = $sum > 0 ? $r[$key] / $sum * 100 : 0.0;
            $r['share'] = round($share, 1);
            $before = $cum;
            $cum += $share;
            $r['cum'] = round($cum, 1);
            $r['abc'] = $sum <= 0 ? 'C' : ($before < $aCut ? 'A' : ($before < $bCut ? 'B' : 'C'));
            $r['class'] = $r['abc'].$r['xyz'];
            $matrix[$r['class']] = ($matrix[$r['class']] ?? 0) + 1;
        }
        unset($r);
        ksort($matrix);
        $grid = implode('  ·  ', array_map(fn ($k, $n) => "$k: $n", array_keys($matrix), $matrix));

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'qty' => ['Used', 'qty'], 'value' => ['Value used', 'money'], 'share' => ['Share %', 'pct'], 'cum' => ['Cumulative %', 'pct'],
            'abc' => ['ABC', 'text'], 'cv' => ['Variation', 'qty'], 'cover' => [ucfirst($interval).'s with use', 'text'], 'xyz' => ['XYZ', 'text'], 'class' => ['Class', 'text']], 'rows' => $rows,
            'note' => 'Ranked by '.($byQty ? 'quantity used' : 'value used (at the current cost)').': A to '.$aCut.'% cumulative, B to '.$bCut.'%, C the rest. Variation is the spread of use per '.$interval.' against its average: X up to '.($xCv * 100).'%, Y up to '.($yCv * 100).'%, Z above. '
                .'Use is what sales should have used by recipe plus waste, production use and replacements. A dash in XYZ means there is not enough history (under three '.$interval.'s, or no use). Items in each class: '.($grid ?: 'none').'. '
                .'A class is a signal to look closer, not an instruction to remove or reorder anything.'];
    }

    private function supplierDiscounts(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        [$from, $to] = $this->range($p);
        $rows = DB::table('purchase_price_history as h')->join('purchase_orders as o', 'o.id', '=', 'h.purchase_order_id')->where('h.discount_cents', '>', 0)
            ->when($sites !== null, fn ($q) => $q->whereIn('o.site_id', $sites))->whereBetween('h.transaction_date', [$from, $to])->orderBy('h.transaction_date')->orderBy('h.id')
            ->get(['h.*', 'o.number as po']);
        $items = $this->items();
        $sup = \App\Models\Supplier::pluck('name', 'id');
        $out = [];
        $tot = ['gross' => 0, 'disc' => 0, 'net' => 0];
        foreach ($rows as $h) {
            $gross = (float) $h->qty * $h->standard_cents;
            $net = $gross - $h->discount_cents;
            $tot['gross'] += $gross;
            $tot['disc'] += $h->discount_cents;
            $tot['net'] += $net;
            $out[] = ['date' => $h->transaction_date, 'supplier' => $sup[$h->supplier_id] ?? '?', 'po' => $h->po, 'item' => $items[$h->stock_item_id]->name ?? '?', 'qty' => (float) $h->qty, 'standard' => (float) $h->standard_cents,
                'actual' => (float) $h->actual_cents, 'discount' => (float) $h->discount_cents, 'pct' => $gross > 0 ? round($h->discount_cents / $gross * 100, 1) : 0.0, 'net' => $net];
        }
        $out && $out[] = ['date' => null, 'supplier' => 'TOTAL', 'po' => '', 'item' => '', 'qty' => null, 'standard' => null, 'actual' => null, 'discount' => (float) $tot['disc'], 'pct' => $tot['gross'] > 0 ? round($tot['disc'] / $tot['gross'] * 100, 1) : 0.0, 'net' => (float) $tot['net']];

        return ['columns' => ['date' => ['Date', 'date'], 'supplier' => ['Supplier', 'text'], 'po' => ['Order', 'text'], 'item' => ['Item', 'text'], 'qty' => ['Quantity', 'qty'], 'standard' => ['Standard price', 'money'], 'actual' => ['Price paid', 'money'],
            'discount' => ['Discount', 'money'], 'pct' => ['Discount %', 'pct'], 'net' => ['Net purchase', 'money']], 'rows' => $out, 'note' => 'From goods received in the period. The discount is for the quantity received; the standard price stays on the item and the supplier price list.'];
    }

    private function supplierAllowances(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        [$from, $to] = $this->range($p);
        $rows = DB::table('purchase_adjustments as a')->join('purchase_adjustment_items as t', 't.id', '=', 'a.purchase_adjustment_item_id')->join('supplier_invoices as i', 'i.id', '=', 'a.supplier_invoice_id')
            ->when($sites !== null, fn ($q) => $q->whereIn('i.site_id', $sites))->whereBetween('i.invoice_date', [$from, $to])->orderBy('i.invoice_date')->orderBy('a.id')
            ->get(['a.*', 't.name as type', 't.treatment', 'i.invoice_no', 'i.invoice_date', 'i.supplier_id']);
        $sup = \App\Models\Supplier::pluck('name', 'id');
        $out = [];
        $sum = 0;
        foreach ($rows as $a) {
            $sum += $a->approval_status === 'rejected' ? 0 : (int) $a->amount_cents;
            $out[] = ['date' => $a->invoice_date, 'supplier' => $sup[$a->supplier_id] ?? '?', 'invoice' => $a->invoice_no, 'type' => $a->type, 'ref' => (string) $a->reference, 'treatment' => $a->treatment === 'inventory' ? 'Spread over stock' : 'Expense', 'status' => ucfirst($a->approval_status), 'amount' => (float) $a->amount_cents];
        }
        $out && $out[] = ['date' => null, 'supplier' => 'TOTAL (not rejected)', 'invoice' => '', 'type' => '', 'ref' => '', 'treatment' => '', 'status' => '', 'amount' => (float) $sum];

        return ['columns' => ['date' => ['Invoice date', 'date'], 'supplier' => ['Supplier', 'text'], 'invoice' => ['Invoice', 'text'], 'type' => ['Adjustment', 'text'], 'ref' => ['Reference', 'text'], 'treatment' => ['Treatment', 'text'], 'status' => ['Approval', 'text'], 'amount' => ['Amount', 'money']],
            'rows' => $out, 'note' => 'Negative amounts are credits from the supplier. Credits spread over stock lower the cost of what was received; expense credits are booked to their own account.'];
    }

    private function unsaleable(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        $days = max(1, min(730, (int) ($p['days'] ?? 60)));
        $cut = now()->subDays($days);
        $items = $this->items();
        $storages = Storage::when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->pluck('id');
        $held = StockBalance::whereIn('storage_id', $storages)->where('qty', '>', 0)->groupBy('stock_item_id')->selectRaw('stock_item_id, sum(qty) as q, sum(qty * avg_cost) as v')->get();
        $last = $this->ledger($sites)->whereIn('type', self::CONSUMPTION)->groupBy('stock_item_id')->selectRaw('stock_item_id, max(created_at) as t')->pluck('t', 'stock_item_id');
        $first = $this->ledger($sites)->groupBy('stock_item_id')->selectRaw('stock_item_id, min(created_at) as t')->pluck('t', 'stock_item_id');
        $sold = [];
        foreach (app(RecipeService::class)->theoreticalDaily($u, now()->subDays(730)->toDateString(), now()->toDateString(), isset($p['site']) && $p['site'] !== '' ? (int) $p['site'] : null) as $id => $byDay) {
            $sold[$id] = max(array_keys($byDay));
        }
        $rows = [];
        foreach ($held as $h) {
            $i = $items[$h->stock_item_id] ?? null;
            if (! $i) {
                continue;
            }
            $dates = array_filter([isset($last[$i->id]) ? substr((string) $last[$i->id], 0, 10) : null, $sold[$i->id] ?? null]);
            $latest = $dates ? max($dates) : null;
            if ($latest && Carbon::parse($latest)->greaterThanOrEqualTo($cut->copy()->startOfDay())) {
                continue;
            }
            if (! $latest && isset($first[$i->id]) && Carbon::parse((string) $first[$i->id])->greaterThanOrEqualTo($cut)) {
                continue;                       // it only arrived inside the window: it has not had the time to be used yet
            }
            $rows[] = ['code' => $i->code, 'item' => $i->name, 'unit' => $i->unit, 'qty' => round((float) $h->q, 3), 'value' => (float) $h->v, 'last_used' => $latest, 'idle' => $latest ? (int) Carbon::parse($latest)->diffInDays(now()) : null];
        }
        usort($rows, fn ($a, $b) => $b['value'] <=> $a['value']);

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'qty' => ['On hand', 'qty'], 'value' => ['Value tied up', 'money'], 'last_used' => ['Last used', 'date'], 'idle' => ['Days idle', 'qty']], 'rows' => $rows,
            'note' => "Items with stock on hand and no use in the last $days days. \"Last used\" is blank when it has never been used."];
    }

    private function purchaseDiscrepancies(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        [$from, $to] = $this->range($p);
        $tol = (float) config('backoffice.invoice_price_tolerance_pct', 2.0);
        $pos = \App\Models\PurchaseOrder::with(['lines', 'supplier'])->whereIn('status', ['partially_received', 'received', 'closed'])->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))
            ->where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59')->orderByDesc('id')->limit(500)->get();
        $inv = DB::table('supplier_invoice_lines as l')->join('supplier_invoices as i', 'i.id', '=', 'l.supplier_invoice_id')->whereIn('i.purchase_order_id', $pos->pluck('id'))->where('i.status', '!=', 'void')
            ->groupBy('l.purchase_order_line_id')->selectRaw('l.purchase_order_line_id as id, sum(l.qty) as q, max(l.unit_cost_cents) as hi, min(l.unit_cost_cents) as lo')->get()->keyBy('id');
        $items = $this->items();
        $rows = [];
        foreach ($pos as $po) {
            foreach ($po->lines as $l) {
                $iv = $inv[$l->id] ?? null;
                $flags = [];
                if (in_array($po->status, ['received', 'closed'], true) && $l->received_qty + 0.0005 < $l->qty) {
                    $flags[] = 'Short delivery';
                }
                if ($l->received_qty > $l->qty + 0.0005) {
                    $flags[] = 'Over-delivered';
                }
                if ($l->received_qty - 0.0005 > (float) ($iv->q ?? 0) && in_array($po->status, ['received', 'closed'], true)) {
                    $flags[] = 'Received, not invoiced';
                }
                if ($iv && (float) $iv->q > $l->received_qty + 0.0005) {
                    $flags[] = 'Invoiced more than received';
                }
                if ($iv && $l->unit_cost_cents > 0 && max(abs($iv->hi - $l->unit_cost_cents), abs($iv->lo - $l->unit_cost_cents)) / $l->unit_cost_cents * 100 > $tol) {
                    $flags[] = 'Invoice price differs';
                }
                if (! $flags) {
                    continue;
                }
                $rows[] = ['po' => $po->number, 'supplier' => $po->supplier->name, 'item' => $items[$l->stock_item_id]->name ?? '?', 'ordered' => (float) $l->qty, 'received' => (float) $l->received_qty, 'invoiced' => (float) ($iv->q ?? 0),
                    'po_price' => (float) $l->unit_cost_cents, 'inv_price' => $iv ? (float) $iv->hi : null, 'flags' => implode(', ', $flags)];
            }
        }

        return ['columns' => ['po' => ['Order', 'text'], 'supplier' => ['Supplier', 'text'], 'item' => ['Item', 'text'], 'ordered' => ['Ordered', 'qty'], 'received' => ['Received', 'qty'], 'invoiced' => ['Invoiced', 'qty'], 'po_price' => ['Order price', 'money'],
            'inv_price' => ['Invoice price', 'money'], 'flags' => ['Problem', 'text']], 'rows' => $rows, 'note' => "Orders created in the period that have had goods received. Price differences beyond $tol% are flagged."];
    }

    private function supplierRating(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        [$from, $to] = $this->range($p);
        $pos = \App\Models\PurchaseOrder::with('lines')->whereNotIn('status', ['draft', 'cancelled'])->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))
            ->where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59')->get();
        $lastIn = DB::table('goods_receipts')->whereIn('purchase_order_id', $pos->pluck('id'))->groupBy('purchase_order_id')->selectRaw('purchase_order_id as id, max(created_at) as t')->pluck('t', 'id');
        $names = \App\Models\Supplier::pluck('name', 'id');
        $today = now()->toDateString();
        $by = [];
        foreach ($pos as $po) {
            $r = &$by[$po->supplier_id];
            $r ??= ['supplier' => $names[$po->supplier_id] ?? '?', 'orders' => 0, 'delivered' => 0, 'value' => 0.0, 'late' => 0, 'short' => 0, 'on_time' => 0];
            $r['orders']++;
            $done = in_array($po->status, ['received', 'closed'], true);
            $got = $po->lines->sum('received_qty') > 0;
            $late = false;
            if ($po->expected_date) {
                $exp = $po->expected_date->toDateString();
                $late = isset($lastIn[$po->id]) ? substr((string) $lastIn[$po->id], 0, 10) > $exp : (! $done && $exp < $today);
            }
            if ($done && $got) {
                $r['delivered']++;
                $r['value'] += $po->lines->sum(fn ($l) => (float) $l->received_qty * $l->unit_cost_cents);
                $late || $r['on_time']++;
                $po->lines->contains(fn ($l) => $l->received_qty + 0.0005 < $l->qty) && $r['short']++;
            }
            $late && $r['late']++;
            unset($r);
        }
        $rows = array_values(array_map(fn ($r) => $r + ['pct' => $r['delivered'] ? round($r['on_time'] / $r['delivered'] * 100, 1) : null], $by));
        usort($rows, fn ($a, $b) => $b['value'] <=> $a['value']);

        return ['columns' => ['supplier' => ['Supplier', 'text'], 'orders' => ['Orders placed', 'qty'], 'delivered' => ['Delivered', 'qty'], 'value' => ['Value delivered', 'money'], 'late' => ['Late', 'qty'], 'short' => ['Delivered short', 'qty'], 'pct' => ['On time %', 'pct']],
            'rows' => $rows, 'note' => 'Orders created in the period and sent for approval or later. An order is late when its last delivery came after the expected date, or it is still open past that date.'];
    }

    private function purchasePrices(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        [$from, $to] = $this->range($p);
        $rows = DB::table('goods_receipt_lines as l')->join('goods_receipts as r', 'r.id', '=', 'l.goods_receipt_id')->join('purchase_orders as o', 'o.id', '=', 'r.purchase_order_id')
            ->when($sites !== null, fn ($q) => $q->whereIn('r.site_id', $sites))->where('r.created_at', '>=', $from.' 00:00:00')->where('r.created_at', '<=', $to.' 23:59:59')
            ->orderBy('l.id')->get(['o.supplier_id', 'l.stock_item_id', 'l.qty', 'l.unit_cost_cents'])->groupBy(fn ($x) => $x->supplier_id.'|'.$x->stock_item_id);
        $items = $this->items();
        $sup = \App\Models\Supplier::pluck('name', 'id');
        $out = [];
        foreach ($rows as $k => $g) {
            [$sid, $iid] = array_map('intval', explode('|', $k));
            $q = $g->sum(fn ($x) => (float) $x->qty);
            $spend = $g->sum(fn ($x) => (float) $x->qty * $x->unit_cost_cents);
            $out[] = ['supplier' => $sup[$sid] ?? '?', 'code' => $items[$iid]->code ?? '', 'item' => $items[$iid]->name ?? '?', 'unit' => $items[$iid]->unit ?? '', 'low' => (float) $g->min('unit_cost_cents'), 'high' => (float) $g->max('unit_cost_cents'),
                'avg' => $q > 0 ? $spend / $q : 0.0, 'last' => (float) $g->last()->unit_cost_cents, 'qty' => round($q, 3), 'spend' => $spend];
        }
        usort($out, fn ($a, $b) => [$a['item'], $a['supplier']] <=> [$b['item'], $b['supplier']]);

        return ['columns' => ['supplier' => ['Supplier', 'text'], 'code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'low' => ['Lowest', 'money'], 'high' => ['Highest', 'money'], 'avg' => ['Average', 'money'],
            'last' => ['Latest', 'money'], 'qty' => ['Quantity', 'qty'], 'spend' => ['Spend', 'money']], 'rows' => $out, 'note' => 'From goods received in the period; the average is weighted by quantity.'];
    }

    // ------------------------------------------------------------ cost method reports

    private function method(array $p): string
    {
        return CostMethodService::normalize($p['method'] ?? null);
    }

    private function costMethods(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        $storageId = $this->storageParam($p, $sites);
        [$from, $to] = $this->range($p);
        $items = $this->items();
        $cmp = CostMethodService::compare($sites, $storageId, $from, $to, ['production_use', 'waste', 'substitution', 'count', 'adjustment', 'return_out']);
        $rows = [];
        $short = 0.0;
        foreach ($cmp as $id => $c) {
            $i = $items[$id] ?? null;
            if (! $i || (abs($c['close_qty']) < 0.0005 && $c['used_qty'] < 0.0005)) {
                continue;
            }
            $short += $c['short'];
            $rows[] = ['code' => $i->code, 'item' => $i->name, 'unit' => $i->unit, 'used_qty' => round($c['used_qty'], 3),
                'used_mwac' => round($c['used']['mwac']), 'used_fifo' => round($c['used']['fifo']), 'used_lifo' => round($c['used']['lifo']),
                'used_diff' => round($c['used']['fifo'] - $c['used']['lifo']),
                'close_qty' => round($c['close_qty'], 3), 'close_mwac' => round($c['close']['mwac']), 'close_fifo' => round($c['close']['fifo']), 'close_lifo' => round($c['close']['lifo'])];
        }
        usort($rows, fn ($a, $b) => $a['item'] <=> $b['item']);
        $tot = ['code' => '', 'item' => 'TOTAL', 'unit' => ''];
        foreach (['used_mwac', 'used_fifo', 'used_lifo', 'used_diff', 'close_mwac', 'close_fifo', 'close_lifo'] as $k) {
            $tot[$k] = array_sum(array_column($rows, $k));
        }
        $rows && $rows[] = $tot;

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'used_qty' => ['Quantity used', 'qty'], 'used_mwac' => ['Cost used: average', 'money'], 'used_fifo' => ['Cost used: FIFO', 'money'],
            'used_lifo' => ['Cost used: LIFO', 'money'], 'used_diff' => ['FIFO minus LIFO', 'money'], 'close_qty' => ['On hand', 'qty'], 'close_mwac' => ['Value: average', 'money'], 'close_fifo' => ['Value: FIFO', 'money'], 'close_lifo' => ['Value: LIFO', 'money']],
            'rows' => $rows, 'note' => 'Used = production use, waste, replacements, count losses, adjustments and returns in the period. Average is the cost the books carry; FIFO and LIFO are recalculated from the movements, layer by layer, per storage, and revaluations (landed costs) only move the average.'
                .($short > 0 ? ' For '.round($short, 3).' units, stock left with no purchase left to take it from (a negative balance); those are costed at the booked cost.' : '')];
    }

    private function foodCost(User $u, array $p): array
    {
        $ids = $u->siteIds();
        $one = isset($p['site']) && $p['site'] !== '' ? (int) $p['site'] : null;
        if ($one && ! $u->canSeeSite($one)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        [$from, $to] = $this->range($p);
        $method = $this->method($p);
        $sold = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.status', 'closed')
            ->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)
            ->when($ids !== null, fn ($w) => $w->whereIn('sale_lines.site_id', $ids))->when($one, fn ($w) => $w->where('sale_lines.site_id', $one))
            ->groupBy('sale_lines.sku', 'sale_lines.size', 'sale_lines.name', 'sale_lines.category')
            ->selectRaw('sale_lines.sku as sku, sale_lines.size as size, sale_lines.name as name, sale_lines.category as category, sum(sale_lines.qty) as q, sum(sale_lines.total_cents) as rev')->get();
        $rows = [];
        $recipes = app(RecipeService::class);
        CostMethodService::using($method, function () use ($sold, $recipes, $to, &$rows) {
            foreach ($sold as $l) {
                $d = $l->sku ? $recipes->derive((string) $l->sku, $l->size, $to) : null;
                $qty = round((float) $l->q, 3);
                $rev = (float) $l->rev;
                $cost = $d && $d['cost'] !== null ? $d['cost'] * $qty : null;
                $rows[] = ['category' => (string) $l->category, 'item' => (string) $l->name, 'size' => (string) $l->size, 'qty' => $qty, 'revenue' => round($rev), 'unit_cost' => $d && $d['cost'] !== null ? round((float) $d['cost'], 2) : null,
                    'cost' => $cost === null ? null : round($cost), 'cost_pct' => $cost !== null && $rev > 0 ? round($cost / $rev * 100, 1) : null, 'margin' => $cost === null ? null : round($rev - $cost),
                    'basis' => $d === null ? 'No recipe' : ($d['complete'] ? '' : 'Some ingredients have no cost')];
            }
        });
        usort($rows, fn ($a, $b) => [$a['category'], $a['item'], $a['size']] <=> [$b['category'], $b['item'], $b['size']]);
        $with = array_filter($rows, fn ($r) => $r['cost'] !== null);
        $rev = array_sum(array_column($with, 'revenue'));
        $cost = array_sum(array_column($with, 'cost'));
        if ($rows) {
            $rows[] = ['category' => '', 'item' => 'TOTAL (items with a recipe)', 'size' => '', 'qty' => array_sum(array_column($with, 'qty')), 'revenue' => $rev, 'unit_cost' => null, 'cost' => $cost, 'cost_pct' => $rev > 0 ? round($cost / $rev * 100, 1) : null, 'margin' => $rev - $cost, 'basis' => ''];
        }
        $without = array_sum(array_map(fn ($r) => $r['cost'] === null ? $r['revenue'] : 0, array_filter($rows, fn ($r) => ! str_starts_with($r['item'], 'TOTAL'))));

        return ['columns' => ['category' => ['Category', 'text'], 'item' => ['Item', 'text'], 'size' => ['Size', 'text'], 'qty' => ['Sold', 'qty'], 'revenue' => ['Sales', 'money'], 'unit_cost' => ['Cost per portion', 'money'], 'cost' => ['Food cost', 'money'],
            'cost_pct' => ['Food cost %', 'pct'], 'margin' => ['Margin', 'money'], 'basis' => ['Note', 'text']], 'rows' => $rows,
            'note' => 'Costed on '.CostMethodService::METHODS[$method][0].'. Cost per portion comes from the recipe in force on '.$to.' at current ingredient costs. Sales are as recorded by the till.'
                .($without > 0 ? ' Sales of items with no recipe ('.number_format($without / 100, 2).') are not in the food cost %.' : '')];
    }

    private function consumption(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        [$from, $to] = $this->range($p);
        $method = $this->method($p);
        $one = isset($p['site']) && $p['site'] !== '' ? (int) $p['site'] : null;
        $items = $this->items();
        $theory = [];
        foreach (app(RecipeService::class)->theoreticalDaily($u, $from, $to, $one) as $id => $days) {
            $theory[$id] = array_sum($days);
        }
        $mov = $this->ledger($sites)->where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59')->groupBy('stock_item_id', 'type')->selectRaw('stock_item_id, type, sum(qty) as q')->get()->groupBy('stock_item_id');
        $rows = [];
        foreach ($items as $id => $i) {
            $by = collect($mov[$id] ?? [])->pluck('q', 'type');
            $t = round((float) ($theory[$id] ?? 0), 3);
            $waste = round(-(float) ($by['waste'] ?? 0), 3);
            $prod = round(-(float) ($by['production_use'] ?? 0), 3);
            $counted = isset($by['count']) || isset($by['adjustment']);
            $shortfall = round(-((float) ($by['count'] ?? 0) + (float) ($by['adjustment'] ?? 0)), 3);
            if ($t == 0.0 && $waste == 0.0 && $prod == 0.0 && ! $counted) {
                continue;
            }
            $unit = CostMethodService::unitCost($method, $id, $sites) ?? 0.0;
            $diff = $counted ? round($shortfall - $t, 3) : null;
            $rows[] = ['code' => $i->code, 'item' => $i->name, 'unit' => $i->unit, 'theoretical' => $t, 'counted' => $counted ? $shortfall : null, 'diff' => $diff, 'diff_pct' => $counted && $t > 0 ? round($diff / $t * 100, 1) : null,
                'theory_cost' => round($t * $unit), 'diff_cost' => $diff === null ? null : round($diff * $unit), 'waste' => $waste, 'production' => $prod, 'waste_cost' => round($waste * $unit)];
        }
        usort($rows, fn ($a, $b) => abs((float) ($b['diff_cost'] ?? 0)) <=> abs((float) ($a['diff_cost'] ?? 0)) ?: $a['item'] <=> $b['item']);

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'theoretical' => ['Used per recipes', 'qty'], 'counted' => ['Used per counts', 'qty'], 'diff' => ['Difference', 'qty'], 'diff_pct' => ['Difference %', 'pct'],
            'theory_cost' => ['Recipe cost', 'money'], 'diff_cost' => ['Difference cost', 'money'], 'waste' => ['Waste', 'qty'], 'waste_cost' => ['Waste cost', 'money'], 'production' => ['Used in production', 'qty']], 'rows' => $rows,
            'note' => 'Sales do not take stock out, so a stock count is what shows real use: used per counts is the shortfall counts and adjustments found in the period, and is blank where nothing was counted. A positive difference means more went than the recipes explain (waste not recorded, over-portioning, loss). Quantities are valued at the current '.CostMethodService::METHODS[$method][0].' cost.'];
    }
}
