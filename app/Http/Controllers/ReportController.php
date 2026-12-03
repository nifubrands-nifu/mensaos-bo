<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\Audit;
use App\Services\ReportQuery;
use Illuminate\Http\Request;

/** Sales by shift, waiter, item and category. */
class ReportController extends Controller
{
    public function __construct(private readonly ReportQuery $reports) {}

    public function show(Request $r, string $type)
    {
        abort_unless(isset(ReportQuery::TYPES[$type]), 404);
        [$from, $to, $siteId] = $this->params($r);
        $u = $r->user();

        return view('sales.report', ['type' => $type, 'types' => ReportQuery::TYPES, 'from' => $from, 'to' => $to, 'siteId' => $siteId, 'sites' => Site::visibleTo($u)->orderBy('name')->get(),
            'r' => $this->reports->run($u, $type, $from, $to, $siteId)]);
    }

    public function export(Request $r, string $type)
    {
        abort_unless(isset(ReportQuery::TYPES[$type]), 404);
        [$from, $to, $siteId] = $this->params($r);
        $data = $this->reports->run($r->user(), $type, $from, $to, $siteId);
        Audit::record('report.exported', 'report', $type, null, ['rows' => count($data['rows']), 'from' => $from, 'to' => $to, 'site_id' => $siteId]);

        return response()->streamDownload(function () use ($data) {
            $o = fopen('php://output', 'w');
            fputcsv($o, array_map(fn ($c) => $c[0], array_values($data['columns'])));
            foreach ($data['rows'] as $row) {
                fputcsv($o, array_map(function ($k, $c) use ($row) {
                    $v = $row[$k] ?? null;

                    return match ($c[1]) {
                        'money' => $v === null ? '' : number_format($v / 100, 2, '.', ''),
                        'qty' => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.'),
                        default => $v,
                    };
                }, array_keys($data['columns']), array_values($data['columns'])));
            }
            fclose($o);
        }, "sales-by-$type-$from-to-$to.csv", ['Content-Type' => 'text/csv']);
    }

    /** @return array{0: string, 1: string, 2: ?int} */
    private function params(Request $r): array
    {
        $ok = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        $from = $ok($r->query('from')) ? $r->query('from') : now()->subDays(6)->toDateString();
        $to = $ok($r->query('to')) ? $r->query('to') : now()->toDateString();

        return [$from, $to, $r->query('site_id') ? (int) $r->query('site_id') : null];
    }
}
