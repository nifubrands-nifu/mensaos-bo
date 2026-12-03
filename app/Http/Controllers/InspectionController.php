<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Employee;
use App\Models\Inspection;
use App\Models\InspectionTemplate;
use App\Models\Site;
use App\Models\Task;
use App\Services\HrService;
use App\Services\InspectionService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Spot-check inspection forms, recording an inspection, and the scores by person. */
class InspectionController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly InspectionService $svc, private readonly HrService $hr) {}

    public function index(Request $r)
    {
        $u = $r->user();
        $ok = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4));
        $to = $ok($r->input('to')) ? $r->input('to') : now()->toDateString();
        $from = $ok($r->input('from')) ? $r->input('from') : Carbon::parse($to)->subDays(29)->toDateString();
        $sites = Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get();
        $site = $r->filled('site') && $sites->contains('id', (int) $r->input('site')) ? (int) $r->input('site') : null;
        $rows = Inspection::whereIn('site_id', $site ? [$site] : $sites->pluck('id'))->whereBetween('inspected_at', [$from.' 00:00:00', $to.' 23:59:59'])->orderByDesc('inspected_at')->limit(300)->get();
        $names = Employee::whereIn('id', $rows->pluck('employee_id')->filter()->unique())->pluck('display_name', 'id');
        $by = $rows->whereNotNull('employee_id')->groupBy('employee_id')->map(fn ($g) => ['count' => $g->count(), 'scored' => $g->whereNotNull('score_pct')->count(), 'avg' => $g->whereNotNull('score_pct')->count() ? (int) round($g->whereNotNull('score_pct')->avg('score_pct')) : null, 'fails' => $g->where('passed', false)->count()])->sortByDesc('avg');

        return view('inspections.index', ['rows' => $rows, 'names' => $names, 'by' => $by, 'from' => $from, 'to' => $to, 'site' => $site, 'sites' => $sites, 'siteNames' => $sites->pluck('name', 'id'), 'min' => InspectionService::MIN_FOR_SCORE,
            'inspectors' => \App\Models\User::whereIn('id', $rows->pluck('inspector_id')->filter()->unique())->pluck('name', 'id')]);
    }

    public function templates(Request $r)
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get();
        $tpls = InspectionTemplate::whereIn('site_id', $sites->pluck('id'))->orderBy('site_id')->orderBy('name')->get();
        $edit = $r->filled('edit') ? $tpls->firstWhere('id', (int) $r->input('edit')) : null;

        return view('inspections.templates', ['tpls' => $tpls, 'edit' => $edit, 'sites' => $sites, 'siteNames' => $sites->pluck('name', 'id'), 'site' => $edit?->site_id ?? (int) $r->input('site', $sites->first()?->id)]);
    }

    public function saveTemplate(Request $r)
    {
        return $this->guard(function () use ($r) {
            $tpl = $r->filled('id') ? InspectionTemplate::findOrFail($r->input('id')) : null;
            $this->svc->saveTemplate($r->user(), $tpl, $r->all());

            return redirect()->route('inspections.templates', ['site' => $r->input('site_id')])->with('ok', 'Inspection form saved.');
        });
    }

    public function toggleTemplate(Request $r, InspectionTemplate $tpl)
    {
        return $this->guard(function () use ($r, $tpl) {
            $this->svc->setActive($r->user(), $tpl, ! $tpl->is_active);

            return back()->with('ok', $tpl->is_active ? 'Switched on.' : 'Switched off.');
        });
    }

    public function deleteTemplate(Request $r, InspectionTemplate $tpl)
    {
        return $this->guard(function () use ($r, $tpl) {
            $this->svc->deleteTemplate($r->user(), $tpl);

            return redirect()->route('inspections.templates')->with('ok', 'Inspection form deleted.');
        });
    }

    /** The form to carry out an inspection: pick the form (or arrive from a task that was picked for a check) and mark each point. */
    public function form(Request $r)
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->where('is_active', true)->pluck('id');
        $tpls = InspectionTemplate::whereIn('site_id', $sites)->where('is_active', true)->orderBy('name')->get();
        $task = $r->filled('task') ? Task::whereIn('site_id', $sites)->find((int) $r->input('task')) : null;
        $tpl = $r->filled('template') ? $tpls->firstWhere('id', (int) $r->input('template')) : ($task?->inspection_template_id ? $tpls->firstWhere('id', $task->inspection_template_id) : null);
        $people = $this->hr->scope($u)->where('status', 'active')->when($tpl, fn ($q) => $q)->orderBy('display_name')->get();

        return view('inspections.form', ['tpls' => $tpls, 'tpl' => $tpl, 'task' => $task, 'people' => $people, 'siteNames' => Site::pluck('name', 'id'), 'employee' => $task?->employee_id ? Employee::find($task->employee_id) : null]);
    }

    public function store(Request $r)
    {
        return $this->guard(function () use ($r) {
            $i = $this->svc->record($r->user(), $r->all());

            return redirect()->route('inspections.index')->with('ok', ($i->passed ? 'Passed' : 'Failed').' with '.($i->score_pct ?? 0).'%.'.($i->task_id && ! $i->passed ? ' The task was sent back.' : ''));
        });
    }
}
