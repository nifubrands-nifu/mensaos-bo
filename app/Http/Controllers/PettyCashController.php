<?php

namespace App\Http\Controllers;

use App\Models\FinancialAccount;
use App\Models\ExpenseCategory;
use App\Models\PettyVoucher;
use App\Models\Site;
use App\Services\FinanceService;
use App\Services\PettyCashService;
use App\Support\ApiError;
use App\Support\DateRange;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Petty cash vouchers and the float of each cash location. */
class PettyCashController extends Controller
{
    public function __construct(private readonly PettyCashService $svc) {}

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

    public function index(Request $r)
    {
        $u = $r->user();
        $dr = DateRange::parse($r->all());
        $q = PettyVoucher::with(['account', 'category', 'requester'])->orderByDesc('voucher_date')->orderByDesc('id')->limit(300);
        $dr->apply($q, 'voucher_date');
        $all = $r->input('scope') === 'all' && $u->allows('finance.view');
        if (! $all) {
            $q->where('requested_by', $u->id);
        } elseif (($ids = $u->siteIds()) !== null) {
            $q->where(fn ($x) => $x->whereIn('site_id', $ids)->orWhereNull('site_id'));
        }
        if ($r->filled('status')) {
            $q->where('status', $r->input('status'));
        }
        if ($r->filled('account')) {
            $q->where('financial_account_id', (int) $r->input('account'));
        }
        $locations = PettyCashService::cashLocations($u);

        return view('petty.index', ['dr' => $dr, 'rows' => $q->get(), 'all' => $all, 'canSeeAll' => $u->allows('finance.view'), 'status' => $r->input('status'), 'account' => $r->input('account'),
            'locations' => $locations->map(fn ($a) => ['a' => $a, 'p' => $this->svc->position($a)]), 'banks' => FinancialAccount::where('kind', 'bank')->where('is_active', true)->orderBy('name')->get(),
            'canManage' => $u->allows('finance.manage'), 'labels' => PettyCashService::LABELS]);
    }

    public function form(Request $r, ?PettyVoucher $voucher = null)
    {
        $u = $r->user();
        abort_if($voucher && ! $this->svc->canSee($u, $voucher), 403);
        abort_if($voucher && ! in_array($voucher->status, ['draft', 'rejected'], true), 409, 'Only a draft or rejected voucher can be edited.');

        return view('petty.form', ['v' => $voucher, 'locations' => PettyCashService::cashLocations($u), 'cats' => ExpenseCategory::where('is_active', true)->orderBy('name')->get(), 'sites' => Site::visibleTo($u)->orderBy('name')->get()]);
    }

    public function save(Request $r, ?PettyVoucher $voucher = null)
    {
        return $this->guard(function () use ($r, $voucher) {
            $v = $this->svc->save($r->user(), $voucher, $r->all());
            if ($r->boolean('submit_now')) {
                $this->svc->act($r->user(), $v, 'submit');
            }

            return redirect()->route('petty.show', $v)->with('ok', $r->boolean('submit_now') ? 'Voucher sent for approval.' : 'Voucher saved.');
        });
    }

    public function show(Request $r, PettyVoucher $voucher)
    {
        abort_unless($this->svc->canSee($r->user(), $voucher), 403);

        return view('petty.show', ['v' => $voucher->load('account', 'category', 'requester'), 'labels' => PettyCashService::LABELS, 'u' => $r->user(), 'users' => \App\Models\User::whereIn('id', array_filter([$voucher->approved_by, $voucher->paid_by]))->pluck('name', 'id')]);
    }

    public function act(Request $r, PettyVoucher $voucher, string $action)
    {
        abort_unless($this->svc->canSee($r->user(), $voucher), 403);

        return $this->guard(function () use ($r, $voucher, $action) {
            $this->svc->act($r->user(), $voucher, $action, $r->input('reason'));

            return redirect()->route('petty.show', $voucher)->with('ok', 'Voucher '.strtolower(PettyCashService::LABELS[PettyCashService::MOVES[$action][1]]).'.');
        });
    }

    public function topUp(Request $r, FinancialAccount $account)
    {
        return $this->guard(function () use ($r, $account) {
            $this->svc->topUp($r->user(), $account->id, (int) $r->input('from'), $r->input('amount'));

            return redirect()->route('petty.index')->with('ok', $account->name.' topped up.');
        });
    }
}
