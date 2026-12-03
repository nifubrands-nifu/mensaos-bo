<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\Audit;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportExporter;
use App\Services\Reports\ReportFilters;
use Illuminate\Http\Request;

/** The back-office reports hub: every POS report that the tills sync, with trends, charts and exports. */
class ReportsController extends Controller
{
    public function __construct(private readonly ReportEngine $engine) {}

    public function index(Request $r)
    {
        return $this->show($r, 'overview');
    }

    public function show(Request $r, string $key)
    {
        $f = ReportFilters::fromRequest($r->user(), $r->query());
        $report = $this->engine->build($key, $f);

        return view('reports.show', ['report' => $report, 'f' => $f, 'catalog' => ReportEngine::catalog(), 'groups' => ReportEngine::groups(), 'sites' => Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get(),
            'presets' => ReportFilters::presets(), 'posOnly' => ReportEngine::POS_ONLY, 'excel' => ReportExporter::excelAvailable()]);
    }

    public function export(Request $r, string $key, string $format)
    {
        abort_unless(in_array($format, ['csv', 'xlsx'], true), 404);
        $f = ReportFilters::fromRequest($r->user(), $r->query());
        $report = $this->engine->build($key, $f);
        Audit::record('report.exported', 'report', $key, null, ['format' => $format, 'from' => $f->from, 'to' => $f->to, 'sites' => $f->siteIds, 'currency' => $f->currency], null, $f->siteId, $r->user()->id);
        $name = 'report-'.$key.'-'.$f->from.'-to-'.$f->to;
        if ($format === 'csv') {
            return response(ReportExporter::csv($report), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'.csv"']);
        }
        abort_unless(ReportExporter::excelAvailable(), 501, 'Excel export needs the PHP zip extension. Use CSV instead.');

        return response()->download(ReportExporter::xlsx($report), $name.'.xlsx')->deleteFileAfterSend(true);
    }
}
