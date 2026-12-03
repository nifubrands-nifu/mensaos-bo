<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\AccountPerson;
use App\Models\CorporateAccount;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\FinancialAccount;
use App\Models\GiftCard;
use App\Models\GiftCardLedger;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedger;
use App\Models\LoyaltyRule;
use App\Models\Voucher;
use App\Services\CorporateAccountService;
use App\Services\GiftCardService;
use App\Services\LoyaltyService;
use App\Services\VoucherService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Customer programmes: corporate accounts, loyalty, vouchers, gift cards. */
class ProgramsController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly CorporateAccountService $accounts, private readonly LoyaltyService $loyalty, private readonly VoucherService $vouchers, private readonly GiftCardService $cards) {}

    private function done(string $message, callable $fn)
    {
        return $this->guard(function () use ($message, $fn) {
            $fn();

            return back()->with('ok', $message);
        });
    }

    private function csvResponse(string $body, string $name)
    {
        return response($body, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="'.Str::slug($name).'.csv"']);
    }

    // ------------------------------------------------------------ corporate accounts

    public function accountIndex(Request $r)
    {
        $rows = CorporateAccount::orderBy('number')->get();
        $names = Customer::whereIn('id', $rows->pluck('customer_id'))->pluck('display_name', 'id');

        return view('programs.accounts', ['rows' => $rows, 'names' => $names, 'svc' => $this->accounts, 'companies' => Customer::where('type', 'company')->where('status', 'active')->whereNotIn('id', CorporateAccount::pluck('customer_id'))->orderBy('display_name')->get(['id', 'display_name', 'number']),
            'can' => $r->user()->allows('accounts.manage')]);
    }

    public function accountShow(Request $r, CorporateAccount $account)
    {
        $from = $r->input('from', now()->startOfMonth()->subMonths(2)->toDateString());
        $to = $r->input('to', now()->toDateString());
        try {
            $st = $this->accounts->statement($account, $from, $to);
            $age = $this->accounts->ageing($account, $to);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        }
        if ($r->boolean('csv')) {
            $fh = fopen('php://temp', 'r+');
            foreach ($st['table'] as $row) {
                fputcsv($fh, array_map(fn ($c) => is_string($c) && $c !== '' && in_array($c[0], ['=', '+', '-', '@'], true) && ! is_numeric($c) ? "'".$c : $c, $row), ',', '"', '\\');
            }
            rewind($fh);

            return $this->csvResponse((string) stream_get_contents($fh), 'statement-'.$account->number);
        }

        return view('programs.account', ['a' => $account, 'customer' => Customer::find($account->customer_id), 'st' => $st, 'age' => $age, 'from' => $from, 'to' => $to, 'svc' => $this->accounts, 'people' => AccountPerson::where('corporate_account_id', $account->id)->where('is_active', true)->get(),
            'fin' => FinancialAccount::where('is_active', true)->orderBy('name')->get(), 'can' => $r->user()->allows('accounts.manage'), 'statuses' => CorporateAccountService::STATUSES]);
    }

    public function limitIndex(Request $r)
    {
        $reqs = \App\Models\CreditLimitRequest::orderByRaw("case status when 'pending' then 0 else 1 end")->orderByDesc('id')->limit(200)->get();

        return view('programs.limits', ['reqs' => $reqs, 'can' => $r->user()->allows('accounts.manage'), 'accounts' => CorporateAccount::whereIn('id', $reqs->pluck('corporate_account_id'))->pluck('number', 'id'),
            'names' => \App\Models\User::whereIn('id', $reqs->pluck('requested_by')->merge($reqs->pluck('decided_by'))->filter())->pluck('name', 'id')]);
    }

    public function limitDecide(Request $r, \App\Models\CreditLimitRequest $req)
    {
        return $this->guard(function () use ($r, $req) {
            app(\App\Services\CreditLimitService::class)->decide($r->user(), $req, $r->input('decision') === 'approve', $r->input('note'));

            return back()->with('ok', $r->input('decision') === 'approve' ? 'The new credit limit is in force.' : 'Refused.');
        });
    }

    public function limitWithdraw(Request $r, \App\Models\CreditLimitRequest $req)
    {
        return $this->guard(function () use ($r, $req) {
            app(\App\Services\CreditLimitService::class)->withdraw($r->user(), $req);

            return back()->with('ok', 'Withdrawn.');
        });
    }

    public function accountSave(Request $r)
    {
        return $this->guard(function () use ($r) {
            $a = $this->accounts->save($r->user(), $r->filled('id') ? CorporateAccount::findOrFail((int) $r->input('id')) : null, $r->only(['customer_id', 'credit_limit', 'offline_limit', 'terms_days', 'billing_ref', 'billing_email', 'reason', 'valid_until']));

            return redirect()->route('programs.account', $a)->with('ok', app(\App\Services\CreditLimitService::class)->pendingFor($a) ? 'Saved '.$a->number.'. The higher credit limit is waiting for approval by someone else.' : 'Saved '.$a->number.'.');
        });
    }

    public function accountStatus(Request $r, CorporateAccount $account)
    {
        return $this->done('Updated.', fn () => $this->accounts->setStatus($r->user(), $account, (string) $r->input('status'), $r->input('reason')));
    }

    public function personAdd(Request $r, CorporateAccount $account)
    {
        return $this->done('Added.', fn () => $this->accounts->addPerson($r->user(), $account, $r->only(['name', 'card_number', 'per_txn_limit', 'customer_id'])));
    }

    public function personRemove(Request $r, AccountPerson $person)
    {
        return $this->done('Removed.', fn () => $this->accounts->removePerson($r->user(), $person));
    }

    public function accountPayment(Request $r, CorporateAccount $account)
    {
        return $this->done('Payment recorded.', fn () => $this->accounts->payment($r->user(), $account, $r->input('amount'), (int) $r->input('financial_account_id'), (string) $r->input('reference', '')));
    }

    public function accountAdjust(Request $r, CorporateAccount $account)
    {
        return $this->done('Recorded.', fn () => $this->accounts->adjust($r->user(), $account, (string) $r->input('kind'), $r->input('amount'), (string) $r->input('reason', '')));
    }

    public function accountReverse(Request $r, int $entry)
    {
        return $this->done('Reversed.', fn () => $this->accounts->reverse($r->user(), $entry, (string) $r->input('reason', '')));
    }

    public function accountSync(Request $r)
    {
        return $this->guard(function () use ($r) {
            abort_unless($r->user()->allows('accounts.manage'), 403);
            $res = $this->accounts->syncCharges();

            return back()->with('ok', "Brought in {$res['posted']} account charge(s)".($res['unmatched'] ? "; {$res['unmatched']} had no matching account" : '').($res['over_limit'] ? "; {$res['over_limit']} account(s) are over their limit" : '').'.');
        });
    }

    // ------------------------------------------------------------ loyalty

    public function loyaltyIndex(Request $r)
    {
        $members = LoyaltyAccount::orderByDesc('id')->limit(300)->get();
        $names = Customer::whereIn('id', $members->pluck('customer_id'))->get(['id', 'display_name', 'number'])->keyBy('id');
        $q = trim((string) $r->input('q', ''));
        $found = $q === '' ? collect() : app(\App\Services\CustomerService::class)->search($q, 'active')->whereNotIn('id', LoyaltyAccount::pluck('customer_id'))->limit(15)->get();

        return view('programs.loyalty', ['rules' => LoyaltyRule::orderByDesc('effective_from')->get(), 'members' => $members, 'names' => $names, 'svc' => $this->loyalty, 'q' => $q, 'found' => $found, 'can' => $r->user()->allows('loyalty.manage'), 'current' => $this->loyalty->ruleOn(now()->toDateString())]);
    }

    public function loyaltyShow(Request $r, LoyaltyAccount $la)
    {
        $rows = LoyaltyLedger::where('loyalty_account_id', $la->id)->orderByDesc('id')->limit(200)->get();

        return view('programs.loyalty_member', ['la' => $la, 'customer' => Customer::find($la->customer_id), 'rows' => $rows, 'balance' => $this->loyalty->balance($la), 'tier' => $this->loyalty->tierFor($la->id), 'rule' => $this->loyalty->ruleOn(now()->toDateString()),
            'reversed' => LoyaltyLedger::where('loyalty_account_id', $la->id)->whereNotNull('reverses_id')->pluck('reverses_id')->all(), 'can' => $r->user()->allows('loyalty.manage'), 'statuses' => LoyaltyService::STATUSES]);
    }

    public function loyaltyRule(Request $r)
    {
        return $this->done('Rule saved.', fn () => $this->loyalty->saveRule($r->user(), $r->input('effective_from'), $r->only(['earn_unit', 'points_per_unit', 'redeem_value', 'expiry_months', 'min_redeem_points', 'tiers', 'exclude_methods', 'reason'])));
    }

    public function loyaltyEnroll(Request $r)
    {
        return $this->guard(function () use ($r) {
            $a = $this->loyalty->enroll($r->user(), Customer::findOrFail((int) $r->input('customer_id')));

            return redirect()->route('programs.loyalty.member', $a)->with('ok', 'Enrolled.');
        });
    }

    public function loyaltyAdjust(Request $r, LoyaltyAccount $la)
    {
        return $this->done('Points updated.', fn () => $this->loyalty->adjust($r->user(), $la, $r->input('points'), (string) $r->input('reason', ''), $r->boolean('bonus')));
    }

    public function loyaltyRedeem(Request $r, LoyaltyAccount $la)
    {
        return $this->guard(function () use ($r, $la) {
            $res = $this->loyalty->redeemForUser($r->user(), $la, $r->input('points'), (string) $r->input('order_ref', ''), (string) $r->input('key'));

            return back()->with('ok', $res['points'].' points redeemed, worth '.number_format($res['value_cents'] / 100, 2).'.');
        });
    }

    public function loyaltyStatus(Request $r, LoyaltyAccount $la)
    {
        return $this->done('Updated.', fn () => $this->loyalty->setStatus($r->user(), $la, (string) $r->input('status'), $r->input('reason')));
    }

    public function loyaltyReverse(Request $r, int $entry)
    {
        return $this->done('Reversed.', fn () => $this->loyalty->reverse($r->user(), $entry, (string) $r->input('reason', '')));
    }

    public function loyaltyAccrue(Request $r)
    {
        return $this->guard(function () use ($r) {
            abort_unless($r->user()->allows('loyalty.manage'), 403);
            $res = $this->loyalty->accrue();

            return back()->with('ok', "Posted points for {$res['posted']} sale(s).");
        });
    }

    public function loyaltyExpire(Request $r)
    {
        return $this->guard(function () use ($r) {
            $res = $this->loyalty->expireDue($r->user());

            return back()->with('ok', "Expired {$res['points']} points on {$res['accounts']} account(s).");
        });
    }

    // ------------------------------------------------------------ vouchers

    public function voucherIndex(Request $r)
    {
        $q = Voucher::query();
        if ($r->filled('campaign')) {
            $q->where('campaign', (string) $r->input('campaign'));
        }
        if (in_array($r->input('state'), ['issued', 'void'], true)) {
            $q->where('status', $r->input('state'));
        }
        if ($r->filled('q')) {
            $q->where('code', 'like', '%'.VoucherService::normalize((string) $r->input('q')).'%');
        }
        if ($r->boolean('csv')) {
            abort_unless($r->user()->allows('vouchers.manage'), 403);

            return $this->csvResponse($this->vouchers->csv($q->orderBy('id')->get()->all()), 'vouchers');
        }

        return view('programs.vouchers', ['rows' => $q->orderByDesc('id')->limit(300)->get(), 'campaigns' => Voucher::whereNotNull('campaign')->distinct()->orderBy('campaign')->pluck('campaign'), 'can' => $r->user()->allows('vouchers.manage'),
            'customers' => Customer::where('status', 'active')->orderBy('display_name')->limit(500)->get(['id', 'display_name', 'number'])]);
    }

    public function voucherIssue(Request $r)
    {
        return $this->guard(function () use ($r) {
            $made = $this->vouchers->issue($r->user(), $r->only(['kind', 'value', 'min_spend', 'valid_from', 'valid_to', 'max_uses', 'customer_id', 'campaign', 'code']), (int) ($r->input('count') ?: 1));

            return back()->with('ok', 'Issued '.count($made).' voucher(s)'.(count($made) === 1 ? ': '.$made[0]->code : '. Use the CSV link to download the codes.').'.');
        });
    }

    public function voucherVoid(Request $r, Voucher $voucher)
    {
        return $this->done('Voucher cancelled.', fn () => $this->vouchers->void($r->user(), $voucher, (string) $r->input('reason', '')));
    }

    // ------------------------------------------------------------ gift cards

    public function cardIndex(Request $r)
    {
        $q = GiftCard::query();
        if ($r->filled('q')) {
            $q->where('number', 'like', '%'.GiftCardService::normalize((string) $r->input('q')).'%');
        }
        $rows = $q->orderByDesc('id')->limit(300)->get();
        $bal = GiftCardLedger::whereIn('gift_card_id', $rows->pluck('id'))->selectRaw('gift_card_id, sum(amount_cents) b')->groupBy('gift_card_id')->pluck('b', 'gift_card_id');

        return view('programs.giftcards', ['rows' => $rows, 'bal' => $bal, 'owed' => (int) GiftCardLedger::sum('amount_cents'), 'can' => $r->user()->allows('vouchers.manage')]);
    }

    public function cardShow(Request $r, GiftCard $card)
    {
        return view('programs.giftcard', ['c' => $card, 'rows' => GiftCardLedger::where('gift_card_id', $card->id)->orderByDesc('id')->get(), 'balance' => $this->cards->balance($card), 'can' => $r->user()->allows('vouchers.manage')]);
    }

    public function cardActivate(Request $r)
    {
        return $this->guard(function () use ($r) {
            $c = $this->cards->activate($r->user(), null, $r->input('amount'), (string) $r->input('tender', ''), $r->input('number'), $r->input('pin'), $r->input('expires_on') ?: null, $r->filled('purchaser_id') ? (int) $r->input('purchaser_id') : null);

            return redirect()->route('programs.card', $c)->with('ok', 'Card '.$c->number.' is active.');
        });
    }

    public function cardLoad(Request $r, GiftCard $card)
    {
        return $this->done('Loaded.', fn () => $this->cards->load($r->user(), null, $card, $r->input('amount'), (string) $r->input('tender', '')));
    }

    public function cardAdjust(Request $r, GiftCard $card)
    {
        return $this->done('Adjusted.', fn () => $this->cards->adjust($r->user(), $card, $r->input('amount'), (string) $r->input('reason', '')));
    }

    public function cardVoid(Request $r, GiftCard $card)
    {
        return $this->done('Card cancelled.', fn () => $this->cards->void($r->user(), $card, (string) $r->input('reason', '')));
    }

    public function cardExpire(Request $r)
    {
        return $this->guard(function () use ($r) {
            $res = $this->cards->expireDue($r->user());

            return back()->with('ok', "Expired {$res['cards']} card(s).");
        });
    }
}
