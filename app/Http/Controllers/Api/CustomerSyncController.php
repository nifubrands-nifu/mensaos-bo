<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GiftCard;
use App\Models\Site;
use App\Services\CorporateAccountService;
use App\Services\CustomerFeedService;
use App\Services\GiftCardService;
use App\Services\LoyaltyService;
use App\Services\VoucherService;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/** The till's questions about customers, decided here (docs/SYNC_CONTRACT.md, "Customers, accounts, vouchers, gift cards"). Every write carries a key, so a retry is safe. */
class CustomerSyncController extends Controller
{
    private function site(Request $r): Site
    {
        return $r->attributes->get('site');
    }

    /** GET customers?have=<checksum> */
    public function feed(Request $r, CustomerFeedService $svc): JsonResponse
    {
        $f = $svc->feed($r->attributes->get('site'));
        if ($r->query('have') !== null && hash_equals($f['checksum'], (string) $r->query('have'))) {
            return response()->json(['ok' => true, 'up_to_date' => true, 'checksum' => $f['checksum'], 'max_age_hours' => $f['max_age_hours']]);
        }

        return response()->json(['ok' => true, 'up_to_date' => false] + $f + ['server_time' => now()->toIso8601String()]);
    }

    /** POST accounts/authorize {ref, amount_cents, order_ref, key} */
    public function authorizeAccount(Request $r, CorporateAccountService $svc): JsonResponse
    {
        $in = $r->validate(['ref' => ['required', 'string', 'max:60'], 'amount_cents' => ['required', 'integer', 'min:1'], 'order_ref' => ['required', 'string', 'max:40'], 'key' => ['required', 'string', 'min:8', 'max:64']]);

        return response()->json(['ok' => true] + $svc->authorize($this->site($r), $in['ref'], $in['amount_cents'], $in['order_ref'], $in['key']));
    }

    /** POST customers/assist/start {phone}: texts a code to a guest who has no card or QR. Always answers the same, known number or not. */
    public function assistStart(Request $r, \App\Services\AssistedLookup $svc): JsonResponse
    {
        $in = $r->validate(['phone' => ['required', 'string', 'max:30']]);

        return response()->json(['ok' => true] + $svc->start($this->site($r), $in['phone']));
    }

    /** POST customers/assist/verify {phone, code}: the guest read the code out. */
    public function assistVerify(Request $r, \App\Services\AssistedLookup $svc): JsonResponse
    {
        $in = $r->validate(['phone' => ['required', 'string', 'max:30'], 'code' => ['required', 'string', 'max:10']]);

        return response()->json(['ok' => true, 'customer' => $svc->verify($this->site($r), $in['phone'], $in['code'])]);
    }

    public function voucherCheck(Request $r, VoucherService $svc): JsonResponse
    {
        $in = $r->validate(['code' => ['required', 'string', 'max:30'], 'order_total_cents' => ['required', 'integer', 'min:1'], 'customer' => ['nullable', 'string', 'max:60']]);

        $res = $svc->check($in['code'], $in['order_total_cents'], $this->customerId($in['customer'] ?? null));
        $valid = $res['ok'];
        unset($res['ok']);

        return response()->json(['ok' => true, 'valid' => $valid] + $res);
    }

    public function voucherRedeem(Request $r, VoucherService $svc): JsonResponse
    {
        $in = $r->validate(['code' => ['required', 'string', 'max:30'], 'order_ref' => ['nullable', 'string', 'max:40'], 'order_total_cents' => ['required', 'integer', 'min:1'], 'key' => ['required', 'string', 'min:8', 'max:64'], 'customer' => ['nullable', 'string', 'max:60']]);
        $res = $svc->redeem($this->site($r), $in['code'], $in['order_ref'] ?? '', $in['order_total_cents'], $in['key'], $this->customerId($in['customer'] ?? null));

        $approved = $res['ok'];
        unset($res['ok']);

        return response()->json(['ok' => true, 'approved' => $approved] + $res);
    }

    public function voucherReverse(Request $r, VoucherService $svc): JsonResponse
    {
        $in = $r->validate(['key' => ['required', 'string', 'max:64'], 'reason' => ['required', 'string', 'max:255']]);
        $svc->reverse($this->site($r), null, $in['key'], $in['reason']);

        return response()->json(['ok' => true]);
    }

    private function customerId(?string $ref): ?int
    {
        if (! $ref) {
            return null;
        }
        $c = \App\Models\Customer::where('number', $ref)->orWhere('card_number', $ref)->first();

        return $c ? app(\App\Services\CustomerService::class)->resolve($c->id)?->id : null;
    }

    private function card(string $number): GiftCard
    {
        return app(GiftCardService::class)->find($number) ?? throw new ApiError('No such gift card.', 'NOT_FOUND', 404);
    }

    /** GET gift-cards/{number}?pin= */
    public function giftCard(Request $r, string $number): JsonResponse
    {
        $c = $this->card($number);
        if ($c->pin_hash && ! Hash::check((string) $r->query('pin', ''), $c->pin_hash)) {
            throw new ApiError('The PIN is missing or wrong.', 'BAD_PIN', 403);
        }

        return response()->json(['ok' => true, 'status' => $c->status, 'balance_cents' => app(GiftCardService::class)->balance($c), 'currency' => $c->currency, 'expires_on' => $c->expires_on?->toDateString(), 'series' => $c->series]);
    }

    public function giftCardActivate(Request $r, GiftCardService $svc): JsonResponse
    {
        $in = $r->validate(['amount' => ['required', 'numeric', 'min:0.01'], 'tender' => ['required', 'string', 'max:30'], 'number' => ['nullable', 'string', 'max:25'], 'pin' => ['nullable', 'string', 'max:8'], 'expires_on' => ['nullable', 'date'], 'series' => ['nullable', 'string', 'max:20'], 'key' => ['required', 'string', 'min:8', 'max:64']]);
        $c = $svc->activate(null, $this->site($r), $in['amount'], $in['tender'], $in['number'] ?? null, $in['pin'] ?? null, $in['expires_on'] ?? null, null, $in['key']);
        if (! empty($in['series']) && ! $c->series) {
            $c->forceFill(['series' => strtoupper(trim($in['series']))])->save();
        }

        return response()->json(['ok' => true, 'number' => $c->number, 'balance_cents' => $svc->balance($c)]);
    }

    public function giftCardRedeem(Request $r, GiftCardService $svc): JsonResponse
    {
        $in = $r->validate(['number' => ['required', 'string', 'max:25'], 'pin' => ['nullable', 'string', 'max:8'], 'amount_cents' => ['required', 'integer', 'min:1'], 'order_ref' => ['nullable', 'string', 'max:40'], 'key' => ['required', 'string', 'min:8', 'max:64']]);

        return response()->json(['ok' => true] + $svc->redeem($this->site($r), $this->card($in['number']), $in['amount_cents'], $in['order_ref'] ?? '', $in['key'], $in['pin'] ?? null));
    }

    public function giftCardRefund(Request $r, GiftCardService $svc): JsonResponse
    {
        $in = $r->validate(['key' => ['required', 'string', 'max:64'], 'reason' => ['required', 'string', 'max:255'], 'refund_key' => ['nullable', 'string', 'min:8', 'max:64']]);
        $row = $svc->refund($this->site($r), null, $in['key'], $in['reason'], $in['refund_key'] ?? null);

        return response()->json(['ok' => true, 'balance_cents' => $svc->balance($row->gift_card_id)]);
    }

    /** GET loyalty/{ref} */
    public function loyalty(string $ref, LoyaltyService $svc): JsonResponse
    {
        $a = $svc->find($ref) ?? throw new ApiError('That customer is not a member.', 'NOT_FOUND', 404);
        $tier = $svc->tierFor($a->id);
        $rule = $svc->ruleOn(now()->toDateString());

        return response()->json(['ok' => true, 'status' => $a->status, 'points' => $svc->balance($a), 'tier' => $tier['name'] ?? null, 'point_value_cents' => $rule?->redeem_value_cents, 'min_redeem_points' => $rule?->min_redeem_points]);
    }

    public function loyaltyRedeem(Request $r, LoyaltyService $svc): JsonResponse
    {
        $in = $r->validate(['ref' => ['required', 'string', 'max:60'], 'points' => ['required', 'integer', 'min:1'], 'order_ref' => ['nullable', 'string', 'max:40'], 'key' => ['required', 'string', 'min:8', 'max:64']]);
        $a = $svc->find($in['ref']) ?? throw new ApiError('That customer is not a member.', 'NOT_FOUND', 404);

        return response()->json(['ok' => true] + $svc->redeem($a, $in['points'], $in['order_ref'] ?? '', $in['key'], $this->site($r)));
    }

    public function loyaltyReverse(Request $r, LoyaltyService $svc): JsonResponse
    {
        $in = $r->validate(['key' => ['required', 'string', 'max:64'], 'reason' => ['required', 'string', 'max:255']]);
        $svc->reverseRedeemByKey($this->site($r), $in['key'], $in['reason']);

        return response()->json(['ok' => true]);
    }
}
