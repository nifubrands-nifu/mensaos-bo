<?php

namespace App\Http\Controllers;

use App\Models\AccountEntry;
use App\Models\FinancialAccount;
use App\Models\PettyVoucher;
use App\Models\RecurringBill;
use App\Models\Site;
use App\Services\FinanceService;
use Illuminate\Http\Request;

/** Where the money is, what is about to leave, and what moved in the last 30 days. */
class CashPositionController extends Controller
{
    public function index(Request $r)
    {
        $u = $r->user();
        $accts = FinancialAccount::where('is_active', true)->orderBy('kind')->orderBy('name')->get()->filter(fn ($a) => $a->site_id === null || $u->canSeeSite($a->site_id))->values();
        $ids = $accts->pluck('id');
        $bal = AccountEntry::whereIn('financial_account_id', $ids)->selectRaw('financial_account_id id, sum(amount_cents) s')->groupBy('financial_account_id')->pluck('s', 'id');
        $locations = $accts->map(fn ($a) => ['a' => $a, 'balance' => (int) ($bal[$a->id] ?? 0)]);
        $horizon = now()->addDays(30)->toDateString();
        $bills = RecurringBill::with('payment')->where('status', 'due')->whereDate('due_date', '<=', $horizon)->orderBy('due_date')->get()
            ->filter(fn ($b) => $b->payment->site_id === null || $u->canSeeSite($b->payment->site_id))->values();
        $vouchers = PettyVoucher::whereIn('financial_account_id', $ids)->where('status', 'approved')->sum('amount_cents');
        $moves = AccountEntry::whereIn('financial_account_id', $ids)->where('created_at', '>=', now()->subDays(30))->whereNotIn('type', ['transfer_in', 'transfer_out', 'reversal', 'opening'])
            ->selectRaw('type, sum(case when amount_cents > 0 then amount_cents else 0 end) money_in, sum(case when amount_cents < 0 then -amount_cents else 0 end) money_out')->groupBy('type')->get();

        return view('cash.position', ['locations' => $locations, 'kinds' => FinanceService::KINDS, 'cashTotal' => (int) $locations->sum('balance'), 'bills' => $bills, 'billsTotal' => (int) $bills->sum('amount_cents'),
            'vouchersApproved' => (int) $vouchers, 'moves' => $moves, 'siteNames' => Site::pluck('name', 'id')]);
    }
}
