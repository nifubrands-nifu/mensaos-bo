<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Sale;
use App\Models\Site;
use App\Services\ShiftDeskService;
use Illuminate\Http\Request;

/** The Till Shift Manager: shifts by colour, one shift's X or Z report with its receipts, one receipt, and verification. */
class TillShiftController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly ShiftDeskService $svc) {}

    public function index(Request $r)
    {
        $u = $r->user();
        $f = $r->only(['site_id', 'from', 'to', 'state', 'q']);
        $ids = $u->siteIds();

        $list = $this->svc->listing($u, $f);

        return view('till.index', $list + ['employees' => \App\Models\Employee::whereIn('number', $list['rows']->pluck('cashier_code')->filter()->unique())->get()->keyBy('number'),'f' => $f, 'states' => ShiftDeskService::STATES, 'sites' => Site::when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('name')->get(['id', 'name', 'code']),
            'siteNames' => Site::pluck('name', 'id'), 'canVerify' => $u->allows('shifts.verify')]);
    }

    public function show(Request $r, int $shift)
    {
        $u = $r->user();
        $s = $this->svc->find($u, $shift);

        return view('till.show', $this->svc->report($s) + ['site' => Site::find($s->site_id), 'canVerify' => $u->allows('shifts.verify'), 'states' => ShiftDeskService::STATES, 'employees' => \App\Models\Employee::whereIn('status', ['active', 'pending'])->orderBy('display_name')->get(['id', 'display_name']), 'cashierEmployee' => $this->svc->cashierEmployee($s), 'reviewer' => $s->reviewed_by ? \App\Models\User::whereKey($s->reviewed_by)->value('name') : null]);
    }

    public function receipt(Request $r, Sale $sale)
    {
        return view('till.receipt', $this->svc->receipt($r->user(), $sale) + ['site' => Site::find($sale->site_id)]);
    }

    private function back(int $id, string $msg)
    {
        return redirect()->route('till.shift', $id)->with('ok', $msg);
    }

    public function mode(Request $r, int $shift)
    {
        return $this->guard(function () use ($r, $shift) {
            $s = $this->svc->find($r->user(), $shift);
            $label = (string) $r->input('mode');
            $this->svc->verifyMode($r->user(), $s, $label, $r->only(['action', 'received', 'employee_id', 'reason']));

            return $this->back($s->id, $label.' verified.');
        });
    }

    public function cash(Request $r, int $shift)
    {
        return $this->guard(function () use ($r, $shift) {
            $s = $this->svc->find($r->user(), $shift);
            $this->svc->verifyCash($r->user(), $s, $r->only(['action', 'employee_id', 'reason']));

            return $this->back($s->id, 'Cash verified.');
        });
    }

    public function accept(Request $r, int $shift)
    {
        return $this->guard(function () use ($r, $shift) {
            $s = $this->svc->find($r->user(), $shift);
            $this->svc->accept($r->user(), $s, $r->input('note'));

            return $this->back($s->id, 'Shift accepted.');
        });
    }

    /** Put the shift's cash into a safe, or bank it with the slip. */
    public function place(Request $r, int $shift)
    {
        return $this->guard(function () use ($r, $shift) {
            $s = $this->svc->find($r->user(), $shift);
            app(\App\Services\CashHandlingService::class)->place($r->user(), $s, (int) $r->input('account'), $r->input('amount'), $r->input('reference'), $r->input('note'), $r->file('slip'));

            return $this->back($s->id, 'Cash placed.');
        });
    }

    public function undoPlace(Request $r, int $shift, \App\Models\ShiftCashPlacement $placement)
    {
        return $this->guard(function () use ($r, $shift, $placement) {
            $s = $this->svc->find($r->user(), $shift);
            abort_unless($placement->shift_id === $s->id, 404);
            app(\App\Services\CashHandlingService::class)->undoPlacement($r->user(), $placement, (string) $r->input('reason'));

            return $this->back($s->id, 'Placement undone. Place the cash again.');
        });
    }

    public function reopen(Request $r, int $shift)
    {
        return $this->guard(function () use ($r, $shift) {
            $s = $this->svc->find($r->user(), $shift);
            $this->svc->reopen($r->user(), $s, (string) $r->input('reason'));

            return $this->back($s->id, 'Shift reopened. Its sales were taken out of the books until it is accepted again.');
        });
    }

    public function undo(Request $r, int $shift)
    {
        return $this->guard(function () use ($r, $shift) {
            $s = $this->svc->find($r->user(), $shift);
            $this->svc->undoDecision($r->user(), $s, (int) $r->input('decision'), (string) $r->input('reason'));

            return $this->back($s->id, 'Decision undone. You can verify it again.');
        });
    }
}
