<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\StaffCharge;
use App\Models\StaffChargeDeduction;
use App\Models\StaffChargePayment;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * What staff owe the business (till shortages and bills put on them) and how it is taken back: through a payroll run, as an other deduction on the
 * payslip. A deduction is planned in a draft or calculated run (and can be undone there), becomes recovered when the run is approved and goes back to
 * owing if the run is voided. A charge can also be waived, which writes it off as a cost. Everything posts against Staff owing the business.
 */
class StaffChargeService
{
    private function need(User $u, string $perm = 'payroll.manage'): void
    {
        if (! $u->allows($perm) || $u->siteIds() !== null) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function fail(string $field, string $msg): never
    {
        throw \Illuminate\Validation\ValidationException::withMessages([$field => $msg]);
    }

    /** What is still owed on a charge, not counting what is already lined up in payroll runs. */
    public static function owed(StaffCharge $c): int
    {
        return max(0, (int) $c->amount_cents - (int) $c->recovered_cents);
    }

    /** What is still free to line up: owed less amounts planned in runs that are not yet approved. */
    public static function free(StaffCharge $c): int
    {
        return max(0, self::owed($c) - (int) StaffChargeDeduction::where('staff_charge_id', $c->id)->where('status', 'planned')->sum('amount_cents'));
    }

    /** Open charges with what is owed, for the staff charges screen. */
    public function open(?int $employeeId = null)
    {
        return StaffCharge::where('status', 'open')->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))->orderBy('created_at')->get();
    }

    /** Take (part of) a charge from a payroll run that is still being prepared. */
    public function deduct(User $by, PayrollRun $run, int $chargeId, mixed $amount): StaffChargeDeduction
    {
        $this->need($by);

        return DB::transaction(function () use ($by, $run, $chargeId, $amount) {
            $run = PayrollRun::lockForUpdate()->findOrFail($run->id);
            if (! in_array($run->status, ['draft', 'calculated'], true)) {
                throw new ApiError('This run can no longer be changed.', 'BAD_STATE', 409);
            }
            $c = StaffCharge::lockForUpdate()->findOrFail($chargeId);
            if ($c->status !== 'open') {
                throw new ApiError('That charge is not open.', 'BAD_STATE', 409);
            }
            $free = self::free($c);
            $cents = $amount === null || $amount === '' ? $free : BookingService::cents($amount, 'amount', false);
            if ($cents <= 0 || $cents > $free) {
                $this->fail('amount', 'Enter an amount up to '.number_format($free / 100, 2).', what is still free to deduct.');
            }
            $d = StaffChargeDeduction::create(['staff_charge_id' => $c->id, 'payroll_run_id' => $run->id, 'employee_id' => $c->employee_id, 'amount_cents' => $cents, 'created_by' => $by->id]);
            $run->update(['status' => 'draft']);      // the figures are stale until it is calculated again
            Audit::record('staffcharge.deduct', 'staff_charge', $c->id, null, ['run' => $run->id, 'amount_cents' => $cents]);

            return $d;
        });
    }

    /** Undo a planned deduction: the amount stays owed. */
    public function undo(User $by, StaffChargeDeduction $d): void
    {
        $this->need($by);
        DB::transaction(function () use ($by, $d) {
            $d = StaffChargeDeduction::lockForUpdate()->findOrFail($d->id);
            $run = PayrollRun::lockForUpdate()->findOrFail($d->payroll_run_id);
            if ($d->status !== 'planned' || ! in_array($run->status, ['draft', 'calculated'], true)) {
                throw new ApiError('Only a deduction in a run that is not yet approved can be undone. Void the run to take back an approved one.', 'BAD_STATE', 409);
            }
            Audit::record('staffcharge.deduct_undo', 'staff_charge', $d->staff_charge_id, ['run' => $run->id, 'amount_cents' => $d->amount_cents]);
            $d->delete();
            $run->update(['status' => 'draft']);
        });
    }

    /** The deductions planned for one employee in a run: what the payslip takes. @return \Illuminate\Support\Collection<int, StaffChargeDeduction> */
    public function plannedFor(int $runId, int $employeeId)
    {
        return StaffChargeDeduction::where('payroll_run_id', $runId)->where('employee_id', $employeeId)->where('status', 'planned')->orderBy('id')->get();
    }

    /** The run was approved: what was deducted is recovered. Called inside the approval's transaction. */
    public function recover(User $by, PayrollRun $run): void
    {
        $rows = StaffChargeDeduction::where('payroll_run_id', $run->id)->where('status', 'planned')->get();
        if ($rows->isEmpty()) {
            return;
        }
        $total = (int) $rows->sum('amount_cents');
        $date = $run->period_end->toDateString();
        if (AccountingService::isClosed($date)) {
            $date = now()->toDateString();
        }
        $je = app(AccountingService::class)->post($date, 'Staff charges recovered through payroll '.$run->number, [
            ['account' => ChartService::byKey('other_ded')->id, 'debit' => $total, 'credit' => 0],
            ['account' => ChartService::byKey('staff_receivable')->id, 'debit' => 0, 'credit' => $total],
        ], ['source_type' => 'staff_charge_recovery', 'source_id' => $run->id, 'source_event' => 'recovered', 'prepared_by' => $by->id]);
        foreach ($rows as $d) {
            $d->update(['status' => 'recovered', 'journal_entry_id' => $je?->id]);
            $c = StaffCharge::lockForUpdate()->find($d->staff_charge_id);
            $paid = (int) $c->recovered_cents + (int) $d->amount_cents;
            $c->update(['recovered_cents' => $paid, 'status' => $paid >= (int) $c->amount_cents ? 'recovered' : 'open']);
        }
    }

    /** The run was voided: the recovery is reversed and the amounts are owed again. */
    public function restore(User $by, PayrollRun $run): void
    {
        $rows = StaffChargeDeduction::where('payroll_run_id', $run->id)->where('status', 'recovered')->get();
        if ($rows->isEmpty()) {
            return;
        }
        app(ShiftPostingService::class)->reverse($by, JournalEntry::where('source_type', 'staff_charge_recovery')->where('source_id', $run->id)->where('source_event', 'recovered')->first(), 'Payroll '.$run->number.' voided');
        foreach ($rows as $d) {
            $d->update(['status' => 'cancelled']);
            $c = StaffCharge::lockForUpdate()->find($d->staff_charge_id);
            $left = max(0, (int) $c->recovered_cents - (int) $d->amount_cents);
            $c->update(['recovered_cents' => $left, 'status' => 'open']);
        }
    }

    public const METHODS = ['cash' => 'Cash', 'mpesa' => 'M-Pesa', 'bank' => 'Bank'];

    /** The account the money lands in. */
    public static function accountFor(string $method): int
    {
        isset(self::METHODS[$method]) || throw \Illuminate\Validation\ValidationException::withMessages(['method' => 'Choose how it was paid.']);

        return ChartService::byKey(['cash' => 'cash_on_hand', 'mpesa' => 'mpesa_wallet', 'bank' => 'bank_main'][$method])->id;
    }

    /** The person pays (part of) a charge straight to the business, with no payroll involved. */
    public function settle(User $by, int $chargeId, string $method, mixed $amount, ?string $reference = null): StaffChargePayment
    {
        if (! ($by->allows('payroll.manage') || $by->allows('stock.chargeback'))) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $acct = self::accountFor($method);

        return DB::transaction(function () use ($by, $chargeId, $method, $amount, $reference, $acct) {
            $c = StaffCharge::lockForUpdate()->findOrFail($chargeId);
            $by->canSeeSite((int) $c->site_id) || throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            $c->status === 'open' || throw new ApiError('That charge is not open.', 'BAD_STATE', 409);
            $free = self::free($c);
            $free > 0 || throw new ApiError('Nothing is free to pay: the rest is lined up in a payroll run. Undo that first.', 'BAD_STATE', 409);
            $a = ($amount === null || $amount === '') ? $free : BookingService::cents($amount, 'amount', false);
            $a <= $free || $this->fail('amount', 'No more than '.number_format($free / 100, 2).' can be paid.');
            $p = StaffChargePayment::create(['staff_charge_id' => $c->id, 'amount_cents' => $a, 'method' => $method, 'reference' => $reference ? mb_substr(trim($reference), 0, 80) : null, 'created_by' => $by->id]);
            $je = app(AccountingService::class)->post(now()->toDateString(), 'Staff charge paid by '.(Employee::find($c->employee_id)->display_name ?? 'staff').' ('.self::METHODS[$method].')', [
                ['account' => $acct, 'debit' => $a, 'credit' => 0, 'site' => $c->site_id, 'memo' => $reference],
                ['account' => ChartService::byKey('staff_receivable')->id, 'debit' => 0, 'credit' => $a, 'site' => $c->site_id],
            ], ['site_id' => $c->site_id, 'source_type' => 'staff_charge_payment', 'source_id' => $p->id, 'source_event' => 'paid', 'prepared_by' => $by->id]);
            $p->update(['journal_entry_id' => $je?->id]);
            $paid = (int) $c->recovered_cents + $a;
            $c->update(['recovered_cents' => $paid, 'status' => $paid >= (int) $c->amount_cents ? 'recovered' : 'open']);
            Audit::record('staffcharge.pay', 'staff_charge', $c->id, null, ['amount_cents' => $a, 'method' => $method, 'reference' => $reference], null, $c->site_id);

            return $p;
        });
    }

    /** A payment was recorded by mistake: its journal is reversed and the amount is owed again. */
    public function undoPayment(User $by, int $paymentId, string $reason): StaffChargePayment
    {
        ($by->allows('payroll.manage') || $by->allows('stock.chargeback')) || throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        mb_strlen(trim($reason)) >= 3 || $this->fail('reason', 'Write why the payment is being undone.');

        return DB::transaction(function () use ($by, $paymentId, $reason) {
            $p = StaffChargePayment::lockForUpdate()->findOrFail($paymentId);
            $p->status === 'posted' || throw new ApiError('That payment is already undone.', 'BAD_STATE', 409);
            $c = StaffCharge::lockForUpdate()->findOrFail($p->staff_charge_id);
            $by->canSeeSite((int) $c->site_id) || throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            $c->status === 'waived' && throw new ApiError('That charge was waived.', 'BAD_STATE', 409);
            $p->journal_entry_id && app(ShiftPostingService::class)->reverse($by, JournalEntry::find($p->journal_entry_id), $reason);
            $p->update(['status' => 'reversed']);
            $c->update(['recovered_cents' => max(0, (int) $c->recovered_cents - (int) $p->amount_cents), 'status' => 'open']);
            Audit::record('staffcharge.pay_undo', 'staff_charge', $c->id, ['amount_cents' => $p->amount_cents], null, $reason, $c->site_id);

            return $p;
        });
    }

    /** Forgive what is still owed on a charge: it is written off as a cost. */
    public function waive(User $by, int $chargeId, string $reason): StaffCharge
    {
        $this->need($by);
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            $this->fail('reason', 'Write why the charge is being waived.');
        }

        return DB::transaction(function () use ($by, $chargeId, $reason) {
            $c = StaffCharge::lockForUpdate()->findOrFail($chargeId);
            if ($c->status !== 'open') {
                throw new ApiError('That charge is not open.', 'BAD_STATE', 409);
            }
            if (StaffChargeDeduction::where('staff_charge_id', $c->id)->where('status', 'planned')->exists()) {
                throw new ApiError('Undo its planned payroll deduction first.', 'BAD_STATE', 409);
            }
            $left = self::owed($c);
            $date = now()->toDateString();
            $je = app(AccountingService::class)->post($date, 'Staff charge waived: '.($c->reason ?: '#'.$c->id), [
                ['account' => ChartService::byKey('till_writeoff')->id, 'debit' => $left, 'credit' => 0, 'site' => $c->site_id, 'memo' => $reason],
                ['account' => ChartService::byKey('staff_receivable')->id, 'debit' => 0, 'credit' => $left, 'site' => $c->site_id],
            ], ['site_id' => $c->site_id, 'source_type' => 'staff_charge_waiver', 'source_id' => $c->id, 'source_event' => 'waived', 'reason' => $reason, 'prepared_by' => $by->id]);
            $c->update(['status' => 'waived']);
            Audit::record('staffcharge.waive', 'staff_charge', $c->id, ['owed_cents' => $left], ['journal' => $je?->number], $reason, $c->site_id);

            return $c;
        });
    }
}
