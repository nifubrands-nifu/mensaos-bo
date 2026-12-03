<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\Site;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\InspectionTemplate;
use App\Models\TaskPhoto;
use App\Services\HrService;
use App\Services\TaskService;
use Illuminate\Http\Request;

/** The task board for a day, the templates that make daily tasks from the rota, and checking submitted work. */
class TaskController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly TaskService $svc, private readonly HrService $hr) {}

    private function date(Request $r): string
    {
        $d = (string) $r->input('date', '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4)) ? $d : now()->toDateString();
    }

    public function board(Request $r)
    {
        $u = $r->user();
        $date = $this->date($r);
        $sites = Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get();
        $site = $r->filled('site') ? (int) $r->input('site') : null;
        if ($site && ! $sites->contains('id', $site)) {
            $site = null;
        }
        $made = null;
        if ($date >= now()->toDateString() && $r->isMethod('get')) {
            $made = $this->svc->generate($date, $site);          // makes today's (or a future day's) tasks from the templates; safe to repeat
        }
        $tasks = Task::whereIn('site_id', $site ? [$site] : $sites->pluck('id'))->where('work_date', $date)->where('status', '!=', 'cancelled')->orderBy('due_at')->get();
        $names = Employee::whereIn('id', $tasks->pluck('employee_id')->filter()->unique())->pluck('display_name', 'id');
        $sum = ['total' => $tasks->count(), 'done' => $tasks->whereIn('status', ['submitted', 'verified'])->count(), 'checked' => $tasks->where('status', 'verified')->count(),
            'waiting' => $tasks->where('status', 'submitted')->count(), 'overdue' => $tasks->filter(fn (Task $t) => $t->isOverdue())->count(), 'unassigned' => $tasks->whereNull('employee_id')->whereIn('status', ['open'])->count()];

        return view('tasks.board', ['view' => $r->input('view', 'list'), 'tasks' => $tasks, 'names' => $names, 'sum' => $sum, 'date' => $date, 'site' => $site, 'sites' => $sites, 'siteNames' => $sites->pluck('name', 'id'), 'tz' => $sites->pluck('timezone', 'id'),
            'people' => $this->hr->scope($u)->where('status', 'active')->orderBy('display_name')->get(), 'titles' => JobTitle::orderBy('name')->get(), 'made' => $made,
            'photos' => TaskPhoto::whereIn('task_id', $tasks->pluck('id'))->orderBy('id')->get()->groupBy('task_id'), 'passed' => $tasks->filter(fn (Task $t) => $t->inspect_required && $this->svc->inspectedPass($t))->pluck('id')->flip()]);
    }

    public function templates(Request $r)
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get();
        $tpls = TaskTemplate::whereIn('site_id', $sites->pluck('id'))->orderBy('site_id')->orderBy('title')->get();
        $edit = $r->filled('edit') ? $tpls->firstWhere('id', (int) $r->input('edit')) : null;

        return view('tasks.templates', ['tpls' => $tpls, 'edit' => $edit, 'sites' => $sites, 'siteNames' => $sites->pluck('name', 'id'), 'titles' => JobTitle::orderBy('name')->get(), 'titleNames' => JobTitle::pluck('name', 'id'), 'inspections' => InspectionTemplate::whereIn('site_id', $sites->pluck('id'))->where('is_active', true)->orderBy('name')->get(),
            'site' => $edit?->site_id ?? (int) $r->input('site', $sites->first()?->id), 'days' => [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun']]);
    }

    public function saveTemplate(Request $r)
    {
        return $this->guard(function () use ($r) {
            $tpl = $r->filled('id') ? TaskTemplate::findOrFail($r->input('id')) : null;
            $this->svc->saveTemplate($r->user(), $tpl, $r->all());

            return redirect()->route('tasks.templates', ['site' => $r->input('site_id')])->with('ok', 'Template saved.');
        });
    }

    public function toggleTemplate(Request $r, TaskTemplate $tpl)
    {
        return $this->guard(function () use ($r, $tpl) {
            $this->svc->setActive($r->user(), $tpl, ! $tpl->is_active);

            return back()->with('ok', $tpl->is_active ? 'Switched on.' : 'Switched off.');
        });
    }

    public function deleteTemplate(Request $r, TaskTemplate $tpl)
    {
        return $this->guard(function () use ($r, $tpl) {
            $this->svc->deleteTemplate($r->user(), $tpl);

            return redirect()->route('tasks.templates')->with('ok', 'Template deleted.');
        });
    }

    public function create(Request $r)
    {
        return $this->guard(function () use ($r) {
            $t = $this->svc->createOneOff($r->user(), $r->all());

            return redirect()->route('tasks.board', ['date' => $t->work_date->format('Y-m-d'), 'site' => $t->site_id])->with('ok', 'Task added.');
        });
    }

    public function check(Request $r, Task $task)
    {
        return $this->guard(function () use ($r, $task) {
            $ok = $r->input('decision') === 'approve';
            $this->svc->verify($r->user(), $task, $ok, $r->input('note'));

            return back()->with('ok', $ok ? 'Checked and closed.' : 'Sent back with your note.');
        });
    }

    public function photo(Request $r, int $photo)
    {
        try {
            return response()->file($this->svc->photoPathForManager($r->user(), $photo));
        } catch (\App\Support\ApiError $e) {
            abort($e->status);
        }
    }

    public function cancel(Request $r, Task $task)
    {
        return $this->guard(function () use ($r, $task) {
            $this->svc->cancel($r->user(), $task);

            return back()->with('ok', 'Task cancelled.');
        });
    }
}
