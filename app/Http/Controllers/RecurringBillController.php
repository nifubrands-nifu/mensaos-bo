<?php

namespace App\Http\Controllers;

use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
use App\Models\RecurringBill;
use App\Models\RecurringPayment;
use App\Models\Site;
use App\Services\RecurringBillService;
use App\Support\ApiError;
use App\Support\DateRange;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Standing payments and the bills they make. */
class RecurringBillController extends Controller
{
    public function __construct(private readonly RecurringBillService $svc) {}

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

    private function mine($q, $u)
    {
        if (($ids = $u->siteIds()) !== null) {
            $q->where(fn ($x) => $x->whereIn('site_id', $ids)->orWhereNull('site_id'));
        }

        return $q;
    }

    public function bills(Request $r)
    {
        $u = $r->user();
        $dr = DateRange::parse($r->all());
        $q = RecurringBill::with(['payment', 'account'])->whereHas('payment', fn ($p) => $this->mine($p, $u))->orderBy('due_date')->orderBy('id')->limit(400);
        $dr->apply($q, 'due_date');
        $status = $r->input('status', $dr->active() ? '' : 'due');
        if ($status !== '') {
            $q->where('status', $status);
        }
        $rows = $q->get();

        return view('bills.index', ['rows' => $rows, 'dr' => $dr, 'status' => $status, 'canManage' => $u->allows('finance.manage'), 'dueTotal' => (int) $rows->where('status', 'due')->sum('amount_cents'),
            'overdue' => $rows->filter(fn ($b) => $b->isOverdue())->count()]);
    }

    public function bill(Request $r, RecurringBill $bill)
    {
        $bill->load('payment.category', 'account');
        abort_unless($this->mine(RecurringPayment::whereKey($bill->recurring_payment_id), $r->user())->exists(), 403);

        return view('bills.show', ['b' => $bill, 'methods' => RecurringBillService::METHODS, 'accounts' => FinancialAccount::where('is_active', true)->where('currency', $bill->currency)->orderBy('name')->get()
            ->filter(fn ($a) => $a->site_id === null || $r->user()->canSeeSite($a->site_id))->values(), 'canManage' => $r->user()->allows('finance.manage'), 'canApprove' => $r->user()->allows('finance.approve'),
            'kinds' => collect(RecurringBillService::METHODS)->map(fn ($l, $m) => RecurringBillService::kindsFor($m))]);
    }

    public function billSave(Request $r, RecurringBill $bill)
    {
        return $this->guard(function () use ($r, $bill) {
            $this->svc->amend($r->user(), $bill, $r->all());

            return redirect()->route('bills.show', $bill)->with('ok', 'Bill updated.');
        });
    }

    public function billPay(Request $r, RecurringBill $bill)
    {
        return $this->guard(function () use ($r, $bill) {
            $this->svc->pay($r->user(), $bill, (int) $r->input('financial_account_id'), (string) $r->input('method'), $r->input('reference'), $r->input('paid_on'));

            return redirect()->route('bills.show', $bill)->with('ok', 'Payment posted.');
        });
    }

    public function billAct(Request $r, RecurringBill $bill, string $action)
    {
        return $this->guard(function () use ($r, $bill, $action) {
            $action === 'unpay' ? $this->svc->unpay($r->user(), $bill, (string) $r->input('reason')) : $this->svc->cancel($r->user(), $bill, (string) $r->input('reason'));

            return redirect()->route('bills.show', $bill)->with('ok', $action === 'unpay' ? 'Payment undone.' : 'Bill skipped.');
        });
    }

    public function generate(Request $r)
    {
        abort_unless($r->user()->allows('finance.manage'), 403);
        $n = $this->svc->generate();

        return redirect()->route('bills.index')->with('ok', $n.' new bill'.($n === 1 ? '' : 's').' made.');
    }

    public function templates(Request $r)
    {
        $u = $r->user();
        $rows = $this->mine(RecurringPayment::with(['category', 'account'])->orderByDesc('is_active')->orderBy('name'), $u)->get();

        return view('bills.templates', ['rows' => $rows, 'canManage' => $u->allows('finance.manage'), 'freq' => RecurringBillService::FREQUENCIES, 'methods' => RecurringBillService::METHODS, 'siteNames' => Site::pluck('name', 'id')]);
    }

    public function form(Request $r, ?RecurringPayment $payment = null)
    {
        $u = $r->user();

        return view('bills.form', ['p' => $payment, 'cats' => ExpenseCategory::where('is_active', true)->orderBy('name')->get(), 'sites' => Site::visibleTo($u)->orderBy('name')->get(), 'freq' => RecurringBillService::FREQUENCIES,
            'methods' => RecurringBillService::METHODS, 'accounts' => FinancialAccount::where('is_active', true)->orderBy('name')->get()->filter(fn ($a) => $a->site_id === null || $u->canSeeSite($a->site_id))->values(),
            'kinds' => collect(RecurringBillService::METHODS)->map(fn ($l, $m) => RecurringBillService::kindsFor($m))]);
    }

    public function save(Request $r, ?RecurringPayment $payment = null)
    {
        return $this->guard(function () use ($r, $payment) {
            $this->svc->save($r->user(), $payment, $r->all() + ['is_active' => $r->boolean('is_active'), 'is_variable' => $r->boolean('is_variable')]);

            return redirect()->route('bills.templates')->with('ok', 'Standing payment saved. Its bills are made automatically each period.');
        });
    }

    public function toggle(Request $r, RecurringPayment $payment)
    {
        return $this->guard(function () use ($r, $payment) {
            $this->svc->setActive($r->user(), $payment, ! $payment->is_active);

            return redirect()->route('bills.templates')->with('ok', $payment->is_active ? 'Resumed.' : 'Stopped. Bills already made stay.');
        });
    }
}
