<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\GiftCard;
use App\Models\GiftCardLedger;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Gift cards: a number (and optional PIN), a balance that is the sum of an append-only ledger, loads, redemptions (partial, once per key),
 * refunds, corrections, expiry and cancellation. The money held on cards is a liability: the ledger posts it (see PostingService).
 */
class GiftCardService
{
    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u): void
    {
        if (! $u->allows('vouchers.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function cents(mixed $v, string $field, bool $signed = false): int
    {
        $s = trim(str_replace(',', '', (string) $v));
        if (! preg_match($signed ? '/^-?\d{1,9}(\.\d{1,2})?$/' : '/^\d{1,9}(\.\d{1,2})?$/', $s) || (int) round((float) $s * 100) === 0) {
            $this->fail($field, 'Enter an amount above zero.');
        }

        return (int) round((float) $s * 100);
    }

    public static function normalize(string $n): string
    {
        return preg_replace('/\D+/', '', $n);
    }

    /** 15 random digits plus a Luhn check digit, so a mistyped number is caught before it is looked up. */
    private function newNumber(): string
    {
        do {
            $d = '9';
            for ($i = 0; $i < 14; $i++) {
                $d .= (string) random_int(0, 9);
            }
            $n = $d.self::luhn($d);
        } while (GiftCard::where('number', $n)->exists());

        return $n;
    }

    public static function luhn(string $digits): int
    {
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $i => $ch) {
            $x = (int) $ch * ($i % 2 === 0 ? 2 : 1);
            $sum += $x > 9 ? $x - 9 : $x;
        }

        return (10 - $sum % 10) % 10;
    }

    public function balance(GiftCard|int $c): int
    {
        return (int) GiftCardLedger::where('gift_card_id', $c instanceof GiftCard ? $c->id : $c)->sum('amount_cents');
    }

    public function find(string $number): ?GiftCard
    {
        return GiftCard::where('number', self::normalize($number))->first();
    }

    private function usable(GiftCard $c, ?string $pin): void
    {
        if ($c->status === 'inactive') {
            throw new ApiError('This card has not been activated.', 'BAD_STATE', 409);
        }
        if ($c->status !== 'active') {
            throw new ApiError('This card is '.$c->status.'.', 'BAD_STATE', 409);
        }
        if ($c->expires_on && $c->expires_on->toDateString() < now()->toDateString()) {
            throw new ApiError('This card expired on '.$c->expires_on->toDateString().'.', 'BAD_STATE', 409);
        }
        if ($c->pin_hash && ($pin === null || ! Hash::check($pin, $c->pin_hash))) {
            throw new ApiError('The PIN is missing or wrong.', 'BAD_PIN', 403);
        }
    }

    /** Make a card and load it in one step (a card sold). Idempotent by key for a till; a back-office sale passes none. */
    public function activate(?User $by, ?Site $site, mixed $amount, string $tender, ?string $number = null, ?string $pin = null, ?string $expiresOn = null, ?int $purchaserId = null, ?string $key = null): GiftCard
    {
        if ($by) {
            $this->need($by);
        }
        $c = $this->cents($amount, 'amount');
        $tender = trim($tender);
        if ($tender === '' || mb_strlen($tender) > 30) {
            $this->fail('tender', 'Say how the card was paid for.');
        }
        $exp = $expiresOn ? AccountingService::parseDate($expiresOn, 'expires_on') : null;
        if ($exp && $exp <= now()->toDateString()) {
            $this->fail('expires_on', 'The expiry date must be in the future.');
        }
        if ($pin !== null && $pin !== '' && ! preg_match('/^\d{4,8}$/', $pin)) {
            $this->fail('pin', 'A PIN is 4 to 8 digits.');
        }
        if ($purchaserId && ! Customer::where('id', $purchaserId)->where('status', 'active')->exists()) {
            $this->fail('purchaser', 'Choose an active customer.');
        }
        $num = $number !== null && trim($number) !== '' ? self::normalize($number) : null;
        if ($num !== null && (strlen($num) < 8 || strlen($num) > 19 || GiftCard::where('number', $num)->exists())) {
            $this->fail('number', 'That card number is not valid or already exists.');
        }
        if ($key !== null) {
            $dup = GiftCardLedger::where('idempotency_key', $key)->first();
            if ($dup) {
                return GiftCard::findOrFail($dup->gift_card_id);
            }
        }
        $currency = $site?->currency ?: 'KES';

        try {
            return DB::transaction(function () use ($by, $site, $c, $tender, $num, $pin, $exp, $purchaserId, $key, $currency) {
                $g = GiftCard::create(['number' => $num ?? $this->newNumber(), 'pin_hash' => $pin ? Hash::make($pin) : null, 'status' => 'active', 'currency' => $currency, 'expires_on' => $exp,
                    'sold_site_id' => $site?->id, 'purchaser_id' => $purchaserId, 'activated_at' => now(), 'created_by' => $by?->id]);
                GiftCardLedger::create(['gift_card_id' => $g->id, 'type' => 'load', 'amount_cents' => $c, 'site_id' => $site?->id, 'tender' => $tender, 'idempotency_key' => $key, 'user_id' => $by?->id]);
                Audit::record('giftcard.activate', 'gift_card', $g->id, null, ['amount_cents' => $c, 'tender' => $tender], null, $site?->id);

                return $g;
            });
        } catch (UniqueConstraintViolationException $e) {
            $dup = $key ? GiftCardLedger::where('idempotency_key', $key)->first() : null;
            if ($dup) {
                return GiftCard::findOrFail($dup->gift_card_id);
            }
            throw $e;
        }
    }

    public function load(?User $by, ?Site $site, GiftCard $c, mixed $amount, string $tender, ?string $key = null): GiftCardLedger
    {
        if ($by) {
            $this->need($by);
        }
        $a = $this->cents($amount, 'amount');
        if (trim($tender) === '') {
            $this->fail('tender', 'Say how the top-up was paid for.');
        }
        if ($key && ($dup = GiftCardLedger::where('idempotency_key', $key)->first())) {
            return $dup;
        }

        return DB::transaction(function () use ($by, $site, $c, $a, $tender, $key) {
            $g = GiftCard::lockForUpdate()->findOrFail($c->id);
            $this->usable($g, null);
            $row = GiftCardLedger::create(['gift_card_id' => $g->id, 'type' => 'load', 'amount_cents' => $a, 'site_id' => $site?->id, 'tender' => mb_substr(trim($tender), 0, 30), 'idempotency_key' => $key, 'user_id' => $by?->id]);
            Audit::record('giftcard.load', 'gift_card', $g->id, null, ['amount_cents' => $a], null, $site?->id);

            return $row;
        });
    }

    /** @return array<string, mixed> */
    public function redeem(?Site $site, GiftCard $card, mixed $amountCents, string $orderRef, string $key, ?string $pin = null): array
    {
        if (! is_numeric($amountCents) || (int) $amountCents < 1 || mb_strlen($key) < 8 || mb_strlen($key) > 64 || mb_strlen($orderRef) > 40) {
            throw new ApiError('amount_cents, a key of 8 to 64 characters and a short order reference are needed.', 'INVALID', 422);
        }
        $amount = (int) $amountCents;
        if ($dup = GiftCardLedger::where('idempotency_key', $key)->first()) {
            return ['amount_cents' => -(int) $dup->amount_cents, 'balance_cents' => $this->balance($dup->gift_card_id), 'entry' => $dup->id, 'repeat' => true];
        }
        try {
            return DB::transaction(function () use ($site, $card, $amount, $orderRef, $key, $pin) {
                $g = GiftCard::lockForUpdate()->findOrFail($card->id);
                $this->usable($g, $pin);
                $bal = $this->balance($g);
                if ($amount > $bal) {
                    throw new ApiError('The card has '.number_format($bal / 100, 2).' left.', 'INSUFFICIENT', 422);
                }
                $row = GiftCardLedger::create(['gift_card_id' => $g->id, 'type' => 'redeem', 'amount_cents' => -$amount, 'site_id' => $site?->id, 'order_ref' => $orderRef ?: null, 'idempotency_key' => $key]);
                Audit::record('giftcard.redeem', 'gift_card', $g->id, null, ['amount_cents' => $amount, 'order' => $orderRef], null, $site?->id);

                return ['amount_cents' => $amount, 'balance_cents' => $bal - $amount, 'entry' => $row->id];
            });
        } catch (UniqueConstraintViolationException) {
            $dup = GiftCardLedger::where('idempotency_key', $key)->firstOrFail();

            return ['amount_cents' => -(int) $dup->amount_cents, 'balance_cents' => $this->balance($dup->gift_card_id), 'entry' => $dup->id, 'repeat' => true];
        }
    }

    /** Hand a redemption back (a voided order or refund), once. The card must not be cancelled. */
    public function refund(?Site $site, ?User $by, string $redeemKey, string $reason, ?string $key = null): GiftCardLedger
    {
        if ($by) {
            $this->need($by);
        }
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($site, $by, $redeemKey, $reason, $key) {
            $e = GiftCardLedger::where('idempotency_key', $redeemKey)->where('type', 'redeem')->lockForUpdate()->first() ?? throw new ApiError('No redemption with that key.', 'NOT_FOUND', 404);
            $g = GiftCard::lockForUpdate()->findOrFail($e->gift_card_id);
            if (GiftCardLedger::where('reverses_id', $e->id)->exists()) {
                throw new ApiError('That redemption was already refunded.', 'BAD_STATE', 409);
            }
            if (in_array($g->status, ['void', 'expired'], true)) {
                throw new ApiError('This card is '.$g->status.', so the money cannot go back on it.', 'BAD_STATE', 409);
            }
            $row = GiftCardLedger::create(['gift_card_id' => $g->id, 'type' => 'refund', 'amount_cents' => -$e->amount_cents, 'site_id' => $site?->id, 'order_ref' => $e->order_ref, 'reverses_id' => $e->id, 'reason' => mb_substr(trim($reason), 0, 255), 'user_id' => $by?->id, 'idempotency_key' => $key]);
            Audit::record('giftcard.refund', 'gift_card', $g->id, ['entry' => $e->id], ['amount_cents' => $row->amount_cents], $reason, $site?->id);

            return $row;
        });
    }

    public function adjust(User $by, GiftCard $c, mixed $amount, string $reason): GiftCardLedger
    {
        $this->need($by);
        $a = $this->cents($amount, 'amount', true);
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $c, $a, $reason) {
            $g = GiftCard::lockForUpdate()->findOrFail($c->id);
            if (in_array($g->status, ['void', 'expired', 'inactive'], true)) {
                throw new ApiError('A '.$g->status.' card cannot be adjusted.', 'BAD_STATE', 409);
            }
            if ($a < 0 && $this->balance($g) + $a < 0) {
                throw new ApiError('That would take the balance below zero.', 'BELOW_ZERO', 422);
            }
            $row = GiftCardLedger::create(['gift_card_id' => $g->id, 'type' => 'adjust', 'amount_cents' => $a, 'reason' => mb_substr(trim($reason), 0, 255), 'user_id' => $by->id]);
            Audit::record('giftcard.adjust', 'gift_card', $g->id, null, ['amount_cents' => $a], $reason);

            return $row;
        });
    }

    /** Cancel a card (lost, fraud). What is left on it is written off through an adjustment, so the liability does not linger. */
    public function void(User $by, GiftCard $c, string $reason): GiftCard
    {
        $this->need($by);
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $c, $reason) {
            $g = GiftCard::lockForUpdate()->findOrFail($c->id);
            if (in_array($g->status, ['void', 'expired'], true)) {
                throw new ApiError('That card is already '.$g->status.'.', 'BAD_STATE', 409);
            }
            $bal = $this->balance($g);
            if ($bal > 0) {
                GiftCardLedger::create(['gift_card_id' => $g->id, 'type' => 'adjust', 'amount_cents' => -$bal, 'reason' => 'Card cancelled: '.mb_substr(trim($reason), 0, 230), 'user_id' => $by->id]);
            }
            $g->update(['status' => 'void', 'void_reason' => mb_substr(trim($reason), 0, 255)]);
            Audit::record('giftcard.void', 'gift_card', $g->id, ['balance_cents' => $bal], ['status' => 'void'], $reason);

            return $g;
        });
    }

    /** Cards past their expiry take their balance out of use (written off through an expire row). @return array{cards: int, cents: int} */
    public function expireDue(?User $by = null, ?string $asOf = null): array
    {
        if ($by) {
            $this->need($by);
        }
        $asOf = $asOf ? AccountingService::parseDate($asOf, 'to') : now()->toDateString();
        $r = ['cards' => 0, 'cents' => 0];
        foreach (GiftCard::where('status', 'active')->whereNotNull('expires_on')->where('expires_on', '<', $asOf)->pluck('id') as $id) {
            DB::transaction(function () use ($id, $by, &$r) {
                $g = GiftCard::lockForUpdate()->find($id);
                if (! $g || $g->status !== 'active') {
                    return;
                }
                $bal = $this->balance($g);
                if ($bal > 0) {
                    GiftCardLedger::create(['gift_card_id' => $g->id, 'type' => 'expire', 'amount_cents' => -$bal, 'reason' => 'Expired on '.$g->expires_on->toDateString(), 'user_id' => $by?->id]);
                }
                $g->update(['status' => 'expired']);
                $r['cards']++;
                $r['cents'] += $bal;
                Audit::record('giftcard.expire', 'gift_card', $g->id, null, ['balance_cents' => $bal]);
            });
        }

        return $r;
    }
}
