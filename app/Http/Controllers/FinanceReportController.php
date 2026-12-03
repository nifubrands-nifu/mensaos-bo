<?php

namespace App\Http\Controllers;

use App\Models\GlAccount;
use App\Models\Site;
use App\Services\DimensionService;
use App\Services\FinanceReportService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Sales, ledger and analytics reports for finance. */
class FinanceReportController extends Controller
{
    public function __construct(private readonly FinanceReportService $reports) {}

    public function index(Request $r)
    {
        $u = $r->user();
        $types = collect(FinanceReportService::TYPES)->filter(fn ($t) => $u->allows($t[3]))->groupBy(fn ($t) => $t[4], true);

        $overview = null;
        if ($u->allows('accounting.view')) {
            try {
                $overview = $this->reports->run($u, 'monthly_trends', []);
            } catch (\Throwable) {
                $overview = null;   // the overview is a convenience; the list below still works
            }
        }

        return view('financereports.index', ['groups' => FinanceReportService::GROUPS, 'types' => $types, 'overview' => $overview]);
    }

    public function show(Request $r, string $type)
    {
        abort_unless(isset(FinanceReportService::TYPES[$type]), 404);
        $u = $r->user();
        abort_unless($u->allows(FinanceReportService::TYPES[$type][3]), 403);
        $f = $r->query();
        $res = ['columns' => [], 'rows' => [], 'note' => ''];
        try {
            $res = $this->reports->run($u, $type, $f);
        } catch (ValidationException $e) {
            session()->now('errors', (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag(['form' => collect($e->errors())->flatten()->first()])));
        } catch (ApiError $e) {
            abort($e->status ?? 403, $e->getMessage());
        }
        if ($r->boolean('csv') && $res['columns']) {
            return response($this->reports->csv($res), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="'.Str::slug(FinanceReportService::TYPES[$type][0]).'.csv"']);
        }
        $dims = [];
        if (in_array('dims', FinanceReportService::TYPES[$type][2], true)) {
            foreach (FinanceReportService::DIM_FILTERS as $col => $kind) {
                $dims[$col] = [\App\Models\JournalLine::DIMENSIONS[$col], DimensionService::names($kind)];
            }
        }

        return view('financereports.show', ['type' => $type, 'meta' => FinanceReportService::TYPES[$type], 'res' => $res, 'f' => $f, 'sites' => Site::visibleTo($u)->orderBy('name')->get(), 'accounts' => GlAccount::orderBy('code')->get(), 'dims' => $dims]);
    }
}
