<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeDocument;
use App\Models\JobTitle;
use App\Models\PosRoleTemplate;
use App\Models\Site;
use App\Models\User;
use App\Services\HrService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Employee directory, lifecycle, documents and POS access. */
class HrController extends Controller
{
    public function __construct(private readonly HrService $svc) {}

    private function guard(callable $fn)
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }
    }

    private function visible(Request $r, Employee $e): Employee
    {
        abort_unless($this->svc->canSee($r->user(), $e), 403);

        return $e;
    }

    public function index(Request $r)
    {
        $u = $r->user();
        $base = $this->svc->scope($u);
        $counts = (clone $base)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status');
        $active = (clone $base)->where('status', 'active')->get();
        $issues = $active->filter(fn ($e) => $this->svc->accessBlockers($e))->map(fn ($e) => [$e, $this->svc->accessBlockers($e)])->values();
        $docs = $u->allows('hr.documents') ? $this->svc->expiring($u) : collect();

        $byDept = (clone $base)->where('employees.status', 'active')->leftJoin('departments', 'departments.id', '=', 'employees.department_id')->selectRaw('coalesce(departments.name, ?) as d, count(*) as c', ['No department'])->groupBy('d')->orderByDesc('c')->pluck('c', 'd')->all();

        return view('hr.index', ['byDept' => $byDept, 'counts' => $counts, 'issues' => $issues->take(30), 'docs' => $docs->take(30), 'names' => Employee::whereIn('id', $docs->pluck('employee_id'))->pluck('display_name', 'id'), 'u' => $u]);
    }

    public function employees(Request $r)
    {
        $q = $this->svc->scope($r->user())->orderBy('display_name');
        foreach (['status', 'department_id', 'job_title_id'] as $f) {
            $r->filled($f) && $q->where($f, $r->input($f));
        }
        if ($r->filled('site')) {
            $q->whereIn('employees.id', EmployeeAssignment::where('site_id', (int) $r->input('site'))->select('employee_id'));
        }
        if ($r->filled('q')) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $r->input('q')).'%';
            $q->where(fn ($w) => $w->where('display_name', 'like', $like)->orWhere('number', 'like', $like)->orWhere('email', 'like', $like));
        }

        $rows = $q->limit(500)->get();

        return view('hr.employees', ['rows' => $rows, 'compliance' => $r->user()->allows('hr.documents') ? app(\App\Services\ComplianceService::class)->overall($rows->pluck('id')) : [], 'view' => $r->input('view') === 'list' ? 'list' : 'cards', 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'siteNames' => Site::pluck('name', 'id'), 'assign' => EmployeeAssignment::whereIn('employee_id', $rows->pluck('id'))->whereNull('ends_on')->orderByDesc('is_primary')->get()->unique('employee_id')->pluck('site_id', 'employee_id'), 'f' => $r->only(['status', 'department_id', 'job_title_id', 'site', 'q']), 'departments' => Department::orderBy('name')->get(), 'titles' => JobTitle::orderBy('name')->get(),
            'depNames' => Department::pluck('name', 'id'), 'titleNames' => JobTitle::pluck('name', 'id'), 'u' => $r->user()]);
    }

    public function form(Request $r, ?Employee $employee = null)
    {
        $employee && $this->visible($r, $employee);

        return view('hr.form', ['e' => $employee, 'departments' => Department::where('is_active', true)->orderBy('name')->get(), 'titles' => JobTitle::where('is_active', true)->orderBy('name')->get(),
            'managers' => $this->svc->scope($r->user())->where('status', '!=', 'left')->orderBy('display_name')->get(), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'users' => User::orderBy('name')->get()]);
    }

    public function save(Request $r, ?Employee $employee = null)
    {
        return $this->guard(function () use ($r, $employee) {
            $e = $this->svc->save($r->user(), $employee, $r->all());

            return redirect()->route('hr.show', $e)->with('ok', $employee ? 'Saved.' : "Added {$e->number}. Assign a role template and a PIN, then activate.");
        });
    }

    public function show(Request $r, Employee $employee)
    {
        $u = $r->user();
        $this->visible($r, $employee);
        $tpl = PosRoleTemplate::orderBy('name')->get();
        $canDocs = $u->allows('hr.documents');

        return view('hr.show', ['e' => $employee, 'u' => $u, 'assignments' => $employee->assignments()->get(), 'docs' => $canDocs ? $employee->documents()->get() : collect(), 'canDocs' => $canDocs, 'kinds' => app(\App\Services\ComplianceService::class)->kinds(), 'tracked' => $canDocs ? app(\App\Services\ComplianceService::class)->cells($employee) : [],
            'blockers' => $this->svc->accessBlockers($employee), 'templates' => $tpl, 'tplName' => $tpl->pluck('name', 'id'), 'sites' => Site::visibleTo($u)->orderBy('name')->get(), 'siteNames' => Site::pluck('name', 'id'),
            'titles' => JobTitle::where('is_active', true)->orderBy('name')->get(), 'titleNames' => JobTitle::pluck('name', 'id'), 'dept' => $employee->department_id ? Department::find($employee->department_id)?->name : null,
            'manager' => $employee->manager_id ? Employee::find($employee->manager_id)?->display_name : null, 'pin' => session('pin')]);
    }

    public function act(Request $r, Employee $employee, string $action)
    {
        return $this->guard(function () use ($r, $employee, $action) {
            $this->svc->act($r->user(), $employee, $action, $r->input('reason'), $r->input('end_date'));

            return back()->with('ok', ucfirst($action).' done.');
        });
    }

    public function assign(Request $r, Employee $employee)
    {
        return $this->guard(function () use ($r, $employee) {
            $this->svc->assign($r->user(), $employee, (int) $r->input('site_id'), $r->input('starts_on'), $r->input('ends_on'), $r->input('job_title_id'), $r->boolean('is_primary'));

            return back()->with('ok', 'Assignment added.');
        });
    }

    public function endAssignment(Request $r, EmployeeAssignment $assignment)
    {
        return $this->guard(function () use ($r, $assignment) {
            $this->svc->endAssignment($r->user(), $assignment, $r->input('ends_on'), (string) $r->input('reason'));

            return back()->with('ok', 'Assignment ended.');
        });
    }

    public function template(Request $r, Employee $employee)
    {
        return $this->guard(function () use ($r, $employee) {
            $this->svc->setTemplate($r->user(), $employee, $r->filled('template') ? (int) $r->input('template') : null, $r->input('reason'));

            return back()->with('ok', 'POS role template saved.');
        });
    }

    public function issuePin(Request $r, Employee $employee)
    {
        return $this->guard(fn () => back()->with('pin', $this->svc->issuePin($r->user(), $employee))->with('ok', 'New PIN issued. It is shown once.'));
    }

    public function revokePin(Request $r, Employee $employee)
    {
        return $this->guard(function () use ($r, $employee) {
            $this->svc->revokePin($r->user(), $employee, (string) $r->input('reason'));

            return back()->with('ok', 'PIN revoked.');
        });
    }

    public function addDocument(Request $r, Employee $employee)
    {
        return $this->guard(function () use ($r, $employee) {
            $this->svc->addDocument($r->user(), $employee, $r->all(), $r->file('file'));

            return back()->with('ok', 'Document added.');
        });
    }

    public function compliance(Request $r)
    {
        $m = app(\App\Services\ComplianceService::class)->matrix($r->user(), $r->only(['q', 'site', 'state']));

        return view('hr.compliance', $m + ['f' => $r->only(['q', 'site', 'state']), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'allKinds' => app(\App\Services\ComplianceService::class)->kinds(false), 'u' => $r->user(),
            'svc' => app(\App\Services\ComplianceService::class), 'recent' => \App\Models\ComplianceNotice::orderByDesc('id')->limit(15)->get(), 'names' => Employee::pluck('display_name', 'id'), 'jobTitles' => \App\Models\JobTitle::orderBy('name')->get()]);
    }

    public function rotaRule(Request $r, \App\Models\ComplianceKind $kind)
    {
        return $this->guard(function () use ($r, $kind) {
            app(\App\Services\ComplianceService::class)->saveRotaRule($r->user(), $kind, $r->all());

            return back()->with('ok', 'Rota rule saved for '.$kind->name.'.');
        });
    }

    public function saveKind(Request $r)
    {
        return $this->guard(function () use ($r) {
            app(\App\Services\ComplianceService::class)->saveKind($r->user(), $r->filled('id') ? \App\Models\ComplianceKind::findOrFail($r->input('id')) : null, $r->all() + ['is_required' => false]);

            return back()->with('ok', 'Saved.');
        });
    }

    public function document(Request $r, EmployeeDocument $document)
    {
        try {
            return response()->download($this->svc->openDocument($r->user(), $document), $document->file_name ?: 'document');
        } catch (ApiError $e) {
            abort($e->status, $e->getMessage());
        }
    }

    public function removeDocument(Request $r, EmployeeDocument $document)
    {
        return $this->guard(function () use ($r, $document) {
            $this->svc->removeDocument($r->user(), $document, (string) $r->input('reason'));

            return back()->with('ok', 'Document removed.');
        });
    }

    public function setup(Request $r)
    {
        return view('hr.setup', ['departments' => Department::orderBy('name')->get(), 'titles' => JobTitle::orderBy('name')->get(), 'templates' => PosRoleTemplate::orderBy('name')->get(), 'u' => $r->user(),
            'perms' => config('backoffice.pos_permissions'), 'roles' => HrService::POS_ROLES]);
    }

    public function saveDepartment(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->saveDepartment($r->user(), $r->filled('id') ? Department::findOrFail($r->input('id')) : null, $r->all());

            return back()->with('ok', 'Saved.');
        });
    }

    public function saveTitle(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->saveTitle($r->user(), $r->filled('id') ? JobTitle::findOrFail($r->input('id')) : null, $r->all());

            return back()->with('ok', 'Saved.');
        });
    }

    public function saveSettlement(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->saveSettlement($r->user(), ['multi' => $r->boolean('multi'), 'managers' => $r->boolean('managers')]);

            return back()->with('ok', 'Bill settlement rules saved. They reach the tills with the next staff update.');
        });
    }

    public function restoreTitles(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->restoreBase($r->user());

            return back()->with('ok', 'Base designations checked: anything missing was added.');
        });
    }

    public function saveTemplate(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->saveTemplate($r->user(), $r->filled('id') ? PosRoleTemplate::findOrFail($r->input('id')) : null, $r->all() + ['permissions' => []]);

            return back()->with('ok', 'Role template saved.');
        });
    }
}
