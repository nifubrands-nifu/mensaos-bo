<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Employee;
use App\Models\IncentiveAccrual;
use App\Models\IncentiveProgram;
use App\Models\JobTitle;
use App\Models\PayrollRun;
use App\Models\Site;
use App\Services\IncentiveService;
use Illuminate\Http\Request;

class IncentiveController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly IncentiveService $svc) {}

    public function index(Request $r)
    {
        $from = $r->query('from', now()->startOfMonth()->toDateString());
        $to = $r->query('to', now()->toDateString());
        $earned = IncentiveAccrual::whereBetween('business_date', [$from, $to])->selectRaw('employee_id, sum(case when payable then amount_cents else 0 end) pay, sum(amount_cents) total, count(*) n')->groupBy('employee_id')->get();

        return view('incentives.index', ['programs' => IncentiveProgram::orderByDesc('is_active')->orderBy('name')->get(), 'earned' => $earned, 'names' => Employee::pluck('display_name', 'id'), 'from' => $from, 'to' => $to,
            'runs' => PayrollRun::whereIn('status', ['draft', 'calculated'])->orderByDesc('period_start')->limit(12)->get()]);
    }

    public function form(?IncentiveProgram $program = null)
    {
        return view('incentives.form', ['p' => $program, 'titles' => JobTitle::where('is_active', true)->orderBy('name')->get(), 'people' => Employee::where('status', '!=', 'left')->orderBy('display_name')->get(['id', 'display_name']), 'sites' => Site::orderBy('name')->get()]);
    }

    public function show(Request $r, IncentiveProgram $program)
    {
        $from = $r->query('from', now()->startOfMonth()->toDateString());
        $to = $r->query('to', now()->toDateString());

        return view('incentives.show', ['p' => $program, 'rows' => IncentiveAccrual::where('program_id', $program->id)->whereBetween('business_date', [$from, $to])->orderByDesc('business_date')->get(), 'names' => Employee::pluck('display_name', 'id'), 'from' => $from, 'to' => $to]);
    }

    public function save(Request $r, ?IncentiveProgram $program = null)
    {
        return $this->guard(function () use ($r, $program) {
            $p = $this->svc->save($r->user(), $program, $r->all());

            return redirect()->route('incentives.show', $p)->with('ok', 'Program saved.');
        });
    }

    public function calculate(Request $r)
    {
        return $this->guard(function () use ($r) {
            $v = $r->validate(['from' => 'required|date', 'to' => 'required|date|after_or_equal:from']);
            $n = $this->svc->run($r->user(), $v['from'], $v['to']);

            return redirect()->route('incentives.index', $v)->with('ok', "Calculated: $n earnings worked out or refreshed.");
        });
    }

    public function toPayroll(Request $r, PayrollRun $run)
    {
        return $this->guard(function () use ($r, $run) {
            $n = $this->svc->toPayroll($r->user(), $run);

            return redirect()->route('incentives.index')->with('ok', $n ? "Added to the pay run for $n people. Calculate the run again to see the figures." : 'Nothing unpaid to add for those dates.');
        });
    }
}
