<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Site;
use App\Services\ComboEngine;
use App\Services\LoyaltyCampaigns;
use App\Services\MemberIdentity;
use App\Services\WalletService;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The till's loyalty questions: who is this guest, what does this order earn them, and the guest's money wallets. Only identify spends anything (the one-time code). */
class LoyaltySyncController extends Controller
{
    private function site(Request $r): Site
    {
        return $r->attributes->get('site');
    }

    private function guest(string $ref): Customer
    {
        return Customer::where('number', $ref)->first() ?: throw new ApiError('Guest not found.', 'NOT_FOUND', 404);
    }

    /** POST loyalty/identify {token, order_ref?} */
    public function identify(Request $r, MemberIdentity $svc): JsonResponse
    {
        $in = $r->validate(['token' => ['required', 'string', 'max:40'], 'order_ref' => ['nullable', 'string', 'max:60']]);

        return response()->json(['ok' => true, 'guest' => $svc->resolve($this->site($r), $in['token'], $in['order_ref'] ?? null)]);
    }

    /**
     * POST loyalty/quote {ref?, order_type, total_cents, lines[{id,sku,category,qty,unit_price_cents}]}
     * Safe to repeat. Without a guest only combos that may be sold to anyone apply. Combos are worked out first; campaigns judge what is left.
     */
    public function quote(Request $r, LoyaltyCampaigns $svc, ComboEngine $combos): JsonResponse
    {
        $in = $r->validate(['ref' => ['nullable', 'string', 'max:60'], 'order_type' => ['nullable', 'string', 'max:20'], 'total_cents' => ['required', 'integer', 'min:0'],
            'lines' => ['nullable', 'array', 'max:300'], 'lines.*.id' => ['nullable'], 'lines.*.sku' => ['nullable', 'string', 'max:60'], 'lines.*.category' => ['nullable', 'string', 'max:80'], 'lines.*.qty' => ['nullable', 'numeric'], 'lines.*.unit_price_cents' => ['nullable', 'integer', 'min:0'], 'lines.*.mod_cents' => ['nullable', 'integer', 'min:0'], 'gift_card_series' => ['nullable', 'string', 'max:20']]);
        $site = $this->site($r);
        $c = ! empty($in['ref']) ? $this->guest($in['ref']) : null;
        $cm = $combos->assemble($site, $in['order_type'] ?? null, $in['lines'] ?? [], null, $c === null);
        $res = $c ? $svc->evaluate($site, $c, ['order_type' => $in['order_type'] ?? null, 'total_cents' => max(0, $in['total_cents'] - $cm['saving_cents']), 'lines' => $in['lines'] ?? [], 'gift_card_series' => $in['gift_card_series'] ?? null])
            : ['offers' => [], 'discount_cents' => 0, 'surcharge_cents' => 0, 'custom_discount_percent' => 0, 'bonus_points' => 0, 'gifts' => [], 'messages' => []];
        $res['offers'] = array_map(function ($o) {
            unset($o['effects']);

            return $o;
        }, $res['offers']);
        unset($res['trace']);
        $res['combos'] = $cm['combos'];
        $res['combo_saving_cents'] = $cm['saving_cents'];
        $res['discount_cents'] += $cm['saving_cents'];

        return response()->json(['ok' => true] + $res);
    }

    // ------------------------------------------------------------ wallet

    /** POST wallet/pay {ref, program, amount_cents, order_ref, edge_id, order_cents?, lines?, hold_ref?} */
    public function walletPay(Request $r, WalletService $w): JsonResponse
    {
        $in = $r->validate(['ref' => ['required', 'string', 'max:60'], 'program' => ['required', 'string', 'max:30'], 'amount_cents' => ['required', 'integer', 'min:1'], 'order_ref' => ['required', 'string', 'max:60'],
            'edge_id' => ['required', 'string', 'max:60'], 'order_cents' => ['nullable', 'integer', 'min:0'], 'lines' => ['nullable', 'array', 'max:300'], 'hold_ref' => ['nullable', 'string', 'max:40']]);
        $res = $w->pay($this->site($r), $in['program'], $this->guest($in['ref']), $in['amount_cents'], $in['order_ref'], $in['edge_id'], $in['lines'] ?? [], false, $in['hold_ref'] ?? null, $in['order_cents'] ?? null);

        return response()->json(['ok' => true] + $res);
    }

    /** POST wallet/reverse {edge_id} — a refund of a wallet payment made at this store. */
    public function walletReverse(Request $r, WalletService $w): JsonResponse
    {
        $in = $r->validate(['edge_id' => ['required', 'string', 'max:60']]);
        $row = $w->reversePayment($this->site($r), $in['edge_id'], null, 'Refunded at the till');
        $row || throw new ApiError('No wallet payment with that id.', 'NOT_FOUND', 404);

        return response()->json(['ok' => true, 'ledger_id' => $row->id]);
    }

    /** POST wallet/topup {ref, program, amount_cents, edge_id} — the guest paid money in at the till. The till takes the payment by its own means. */
    public function walletTopup(Request $r, WalletService $w): JsonResponse
    {
        $in = $r->validate(['ref' => ['required', 'string', 'max:60'], 'program' => ['required', 'string', 'max:30'], 'amount_cents' => ['required', 'integer', 'min:1'], 'edge_id' => ['required', 'string', 'max:60']]);
        $site = $this->site($r);
        $p = \Illuminate\Support\Facades\DB::table('wallet_programs')->where('code', $in['program'])->first();
        ($p && $w->applies($p, $site)) || throw new ApiError('That wallet cannot be topped up here.', 'NOT_FOUND', 404);
        $a = $w->openAccount($p, $this->guest($in['ref']));
        $rows = $w->topUp($a->id, $in['amount_cents'], "topup:{$site->id}:{$in['edge_id']}", $site->id, null, 'Top-up at '.$site->name);

        return response()->json(['ok' => true, 'balance_cents' => $w->balance($a->id), 'bonus_cents' => count($rows) > 1 ? $rows[1]->amount_cents : 0]);
    }

    /** POST wallet/hold {ref, program, amount_cents, order_ref?, ttl_minutes?, key} and wallet/release {hold_ref} */
    public function walletHold(Request $r, WalletService $w): JsonResponse
    {
        $in = $r->validate(['ref' => ['required', 'string', 'max:60'], 'program' => ['required', 'string', 'max:30'], 'amount_cents' => ['required', 'integer', 'min:1'], 'order_ref' => ['nullable', 'string', 'max:60'], 'ttl_minutes' => ['nullable', 'integer'], 'key' => ['required', 'string', 'max:60']]);

        return response()->json(['ok' => true] + $w->hold($this->site($r), $in['program'], $this->guest($in['ref']), $in['amount_cents'], $in['order_ref'] ?? null, $in['ttl_minutes'] ?? 120, $in['key']));
    }

    public function walletRelease(Request $r, WalletService $w): JsonResponse
    {
        $in = $r->validate(['hold_ref' => ['required', 'string', 'max:40']]);
        $w->release($in['hold_ref']);

        return response()->json(['ok' => true]);
    }
}
