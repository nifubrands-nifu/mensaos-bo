<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveLedger;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\HrService;
use App\Services\LeaveService;
use Illuminate\Http\Request;

/** Leave requests, balances, types and holidays. */
class LeaveController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly LeaveService $svc, private readonly HrService $hr) {}

    public function index(Request $r)
    {
        $u = $r->user();
        $q = LeaveRequest::whereIn('employee_id', $this->hr->scope($u)->select('employees.id'))->orderByRaw("case status when 'requested' then 0 else 1 end")->orderByDesc('starts_on');
        $r->filled('status') && $q->where('status', $r->input('status'));

        return view('leave.index', ['rows' => $q->limit(300)->get(), 'names' => Employee::pluck('display_name', 'id'), 'types' => LeaveType::orderBy('name')->get(), 'typeNames' => LeaveType::pluck('name', 'id'),
            'holidays' => Holiday::where('on_date', '>=', now()->startOfYear()->toDateString())->orderBy('on_date')->get(), 'status' => $r->input('status'), 'u' => $u,
            'counts' => LeaveRequest::whereIn('employee_id', $this->hr->scope($u)->select('employees.id'))->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status'),
            'offToday' => LeaveRequest::whereIn('employee_id', $this->hr->scope($u)->select('employees.id'))->where('status', 'approved')->where('starts_on', '<=', now()->toDateString())->where('ends_on', '>=', now()->toDateString())->count()]);
    }

    public function form(Request $r)
    {
        return view('leave.form', ['cover' => $this->hr->scope($r->user())->where('status', 'active')->orderBy('display_name')->get(), 'employees' => $this->hr->scope($r->user())->where('status', 'active')->orderBy('display_name')->get(), 'types' => LeaveType::where('is_active', true)->orderBy('name')->get(), 'pick' => $r->input('employee')]);
    }

    public function create(Request $r)
    {
        return $this->guard(function () use ($r) {
            $e = Employee::findOrFail((int) $r->input('employee_id'));
            $req = $this->svc->request($r->user(), $e, (int) $r->input('leave_type_id'), $r->input('starts_on'), $r->input('ends_on'), $r->boolean('half_day'), $r->input('note'), $r->filled('cover_employee_id') ? (int) $r->input('cover_employee_id') : null, $r->file('file'));

            return redirect()->route('leave.show', $req)->with('ok', "{$req->number} requested for {$req->days} day(s).");
        });
    }

    public function show(Request $r, LeaveRequest $leave)
    {
        $u = $r->user();
        $e = Employee::findOrFail($leave->employee_id);
        abort_unless($this->hr->canSee($u, $e), 403);
        $t = LeaveType::find($leave->leave_type_id);
        $bal = $t ? $this->svc->balance($e->id, $t->id) : 0.0;
        $pending = $t ? $this->svc->pending($e->id, $t->id) : 0.0;

        return view('leave.show', ['q' => $leave, 'e' => $e, 'type' => $t, 'balance' => $bal, 'pending' => $pending, 'events' => \App\Models\LeaveEvent::where('leave_request_id', $leave->id)->orderBy('id')->get(),
            'users' => \App\Models\User::pluck('name', 'id'), 'clashes' => $this->svc->clashes($leave), 'names' => Employee::pluck('display_name', 'id'), 'cover' => $leave->cover_employee_id ? Employee::find($leave->cover_employee_id)?->display_name : null,
            'needsRec' => (bool) config('backoffice.hr.leave_require_recommendation'), 'u' => $u]);
    }

    public function calendar(Request $r)
    {
        $C = \Illuminate\Support\Carbon::class;
        $view = in_array($r->input('view'), ['month', 'week', 'day'], true) ? $r->input('view') : 'month';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('d'))) {
            $anchor = $C::createFromFormat('Y-m-d', $r->input('d'))->startOfDay();
        } elseif (preg_match('/^\d{4}-\d{2}$/', (string) $r->input('m'))) {
            $anchor = $C::createFromFormat('Y-m-d', $r->input('m').'-01')->startOfDay();
        } else {
            $anchor = now()->startOfDay();
        }
        $ym = $anchor->format('Y-m');
        [$from, $to] = match ($view) {
            'week' => [$anchor->copy()->startOfWeek($C::MONDAY), $anchor->copy()->endOfWeek($C::SUNDAY)],
            'day' => [$anchor->copy(), $anchor->copy()],
            default => [$anchor->copy()->startOfMonth()->startOfWeek($C::MONDAY), $anchor->copy()->endOfMonth()->endOfWeek($C::SUNDAY)],
        };
        $rows = collect();
        for ($m = $from->copy()->startOfMonth(); $m->lte($to); $m->addMonth()) {
            $rows = $rows->concat($this->svc->month($r->user(), $m->format('Y-m')));
        }
        $rows = $rows->unique('id')->filter(fn ($x) => $x->starts_on->toDateString() <= $to->toDateString() && $x->ends_on->toDateString() >= $from->toDateString())->sortBy('starts_on')->values();

        return view('leave.calendar', ['ym' => $ym, 'view' => $view, 'anchor' => $anchor, 'from' => $from, 'to' => $to, 'rows' => $rows, 'names' => Employee::pluck('display_name', 'id'), 'typeNames' => LeaveType::pluck('name', 'id'),
            'holidays' => Holiday::whereBetween('on_date', [$from->toDateString(), $to->toDateString()])->pluck('name', 'on_date')->mapWithKeys(fn ($n, $d) => [substr((string) $d, 0, 10) => $n]), 'u' => $r->user()]);
    }

    public function recommend(Request $r, LeaveRequest $leave)
    {
        return $this->guard(function () use ($r, $leave) {
            $this->svc->recommend($r->user(), $leave, $r->input('note'));

            return back()->with('ok', 'Recommended. The approvers have been told.');
        });
    }

    public function file(Request $r, LeaveRequest $leave)
    {
        try {
            return response()->file($this->svc->openAttachment($r->user(), $leave));
        } catch (\App\Support\ApiError $e) {
            abort($e->status);
        }
    }

    public function act(Request $r, LeaveRequest $leave, string $action)
    {
        return $this->guard(function () use ($r, $leave, $action) {
            $this->svc->act($r->user(), $leave, $action, $r->input('reason'));

            return back()->with('ok', ucfirst($action).' done.');
        });
    }

    public function balances(Request $r, Employee $employee)
    {
        abort_unless($this->hr->canSee($r->user(), $employee), 403);
        $types = LeaveType::orderBy('name')->get();

        return view('leave.balances', ['e' => $employee, 'types' => $types, 'bal' => $types->mapWithKeys(fn ($t) => [$t->id => ['balance' => $this->svc->balance($employee->id, $t->id), 'pending' => $this->svc->pending($employee->id, $t->id)]]),
            'ledger' => LeaveLedger::where('employee_id', $employee->id)->orderByDesc('id')->limit(100)->get(), 'typeNames' => $types->pluck('name', 'id'), 'u' => $r->user()]);
    }

    public function adjust(Request $r, Employee $employee)
    {
        return $this->guard(function () use ($r, $employee) {
            $this->svc->adjust($r->user(), $employee, (int) $r->input('leave_type_id'), $r->input('days'), (string) $r->input('reason'), $r->input('effective_on'));

            return back()->with('ok', 'Adjustment posted.');
        });
    }

    public function saveType(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->saveType($r->user(), $r->filled('id') ? LeaveType::findOrFail($r->input('id')) : null, $r->all() + ['is_paid' => false, 'allow_negative' => false]);

            return back()->with('ok', 'Leave type saved.');
        });
    }

    public function grantAnnual(Request $r)
    {
        return $this->guard(fn () => back()->with('ok', $this->svc->grantAnnual($r->user(), (int) $r->input('year', now()->year)).' grant(s) posted.'));
    }

    public function addHoliday(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->addHoliday($r->user(), $r->input('on_date'), (string) $r->input('name'));

            return back()->with('ok', 'Holiday added.');
        });
    }

    public function removeHoliday(Request $r, Holiday $holiday)
    {
        return $this->guard(function () use ($r, $holiday) {
            $this->svc->removeHoliday($r->user(), $holiday);

            return back()->with('ok', 'Holiday removed.');
        });
    }
}
