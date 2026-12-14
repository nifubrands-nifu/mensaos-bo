<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\FohSummary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Front of house summary: covers, spend, dishes, top dishes, waiters, chefs and payments for a day or a period. */
class FohSummaryController extends Controller
{
    private function data(Request $r): array
    {
        abort_unless($r->user()->allows('sales.view'), 403);
        $ok = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false;
        $from = $ok($r->query('from')) ? $r->query('from') : now()->toDateString();
        $to = $ok($r->query('to')) ? $r->query('to') : $from;
        $siteId = (int) $r->query('site') ?: null;

        return [app(FohSummary::class)->run($r->user(), $siteId, $from, $to), Site::visibleTo($r->user())->orderBy('name')->get()];
    }

    public function index(Request $r)
    {
        [$f, $sites] = $this->data($r);
        $cur = (string) (DB::table('sales')->whereIn('site_id', $sites->pluck('id'))->groupBy('currency')->orderByRaw('count(*) desc')->value('currency') ?: '');

        return view('business.foh', ['f' => $f, 'sites' => $sites, 'cur' => $cur, 'siteId' => $f['site']]);
    }

    public function csv(Request $r)
    {
        [$f] = $this->data($r);
        $safe = fn ($v) => is_string($v) && $v !== '' && str_contains('=+-@', $v[0]) ? "'".$v : $v;
        $m = fn ($c) => $c === null ? '' : round($c / 100, 2);
        $h = fopen('php://temp', 'r+');
        $put = fn (array $row) => fputcsv($h, $row, ',', '"', '');
        $put(['Front of house summary', $f['from'], $f['to']]);
        $k = $f['kpis'];
        $put([]);
        $put(['Orders', $k['orders']]);
        $put(['Guests', $k['guests']]);
        $put(['Sales', $m($k['sales'])]);
        $put(['Spend per guest', $m($k['per_guest'])]);
        $put(['Average order', $m($k['avg_order'])]);
        $put(['Dishes sold', $k['dishes']]);
        $section = function (string $title, array $head, array $rows) use ($put, $safe) {
            $put([]);
            $put([$title]);
            $put($head);
            foreach ($rows as $r) {
                $put(array_map($safe, $r));
            }
        };
        $section('Sales by hour', ['Hour', 'Orders', 'Guests', 'Sales'], array_map(fn ($x) => [$x['hour'], $x['orders'], $x['guests'], $m($x['sales'])], $f['hours']));
        foreach (['types' => 'By order type', 'waiters' => 'Waiters'] as $key => $title) {
            $section($title, ['Name', 'Orders', 'Guests', 'Sales', 'Average order', 'Spend per guest'], array_map(fn ($x) => [$x['name'], $x['orders'], $x['guests'], $m($x['sales']), $m($x['avg']), $m($x['per_guest'])], $f[$key]));
        }
        $section('Dishes sold', ['Dish', 'Sold', 'Sales', 'Share %'], array_map(fn ($x) => [$x['name'], $x['qty'], $m($x['sales']), $x['share']], $f['dishes']));
        $section('Sales by category', ['Category', 'Sold', 'Sales'], array_map(fn ($x) => [$x['name'], $x['qty'], $m($x['sales'])], $f['categories']));
        $section('Chefs', ['Chef', 'Items', 'Quantity', 'Average seconds to ready'], array_map(fn ($x) => [$x['name'], $x['lines'], $x['qty'], $x['avg_s']], $f['chefs']));
        $section('Payments', ['Payment type', 'Orders', 'Taken', 'Refunded', 'Net', 'Share %'], array_map(fn ($x) => [$x['name'], $x['orders'], $m($x['taken']), $m($x['refunded']), $m($x['net']), $x['share']], $f['payments']));
        rewind($h);

        return response(stream_get_contents($h), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="front-of-house-'.$f['from'].'-'.$f['to'].'.csv"']);
    }
}
