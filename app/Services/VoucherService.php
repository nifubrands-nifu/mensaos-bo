<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Site;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Support\ApiError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Vouchers: a code worth an amount or a percentage, with a validity window, a minimum spend, a use limit and an optional customer.
 * This service is the authority: a redemption is decided here, once per key, under a lock on the voucher, so two tills (or one retry) cannot
 * spend the same use twice. A redemption can be reversed once (a voided order) and hands the use back.
 */
class VoucherService
{
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';   // no 0/O or 1/I/L to misread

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

    public static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[\s\-]+/', '', $code));
    }

    private function newCode(): string
    {
        do {
            $c = '';
            for ($i = 0; $i < 10; $i++) {
                $c .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (Voucher::where('code', $c)->exists());

        return $c;
    }

    /** @return list<Voucher> */
    public function issue(User $by, array $in, int $count = 1): array
    {
        $this->need($by);
        $kind = (string) ($in['kind'] ?? '');
        if (! in_array($kind, ['amount', 'percent'], true)) {
            $this->fail('kind', 'Choose an amount or a percentage.');
        }
        $value = $pct = null;
        if ($kind === 'amount') {
            $s = trim(str_replace(',', '', (string) ($in['value'] ?? '')));
            if (! preg_match('/^\d{1,9}(\.\d{1,2})?$/', $s) || (int) round((float) $s * 100) < 1) {
                $this->fail('value', 'Enter the amount off, above zero.');
            }
            $value = (int) round((float) $s * 100);
        } else {
            $s = trim((string) ($in['value'] ?? ''));
            if (! is_numeric($s) || (float) $s <= 0 || (float) $s > 100) {
                $this->fail('value', 'Enter a percentage above 0 and up to 100.');
            }
            $pct = (int) round((float) $s * 100);
        }
        $min = trim(str_replace(',', '', (string) ($in['min_spend'] ?? '')));
        if ($min !== '' && ! preg_match('/^\d{1,9}(\.\d{1,2})?$/', $min)) {
            $this->fail('min_spend', 'Enter the minimum spend as an amount.');
        }
        $from = ($in['valid_from'] ?? '') === '' ? null : AccountingService::parseDate($in['valid_from'], 'valid_from');
        $to = ($in['valid_to'] ?? '') === '' ? null : AccountingService::parseDate($in['valid_to'], 'valid_to');
        if ($from && $to && $from > $to) {
            $this->fail('valid_to', 'The last day is before the first day.');
        }
        if ($to && $to < now()->toDateString()) {
            $this->fail('valid_to', 'The last day is already past.');
        }
        $max = $in['max_uses'] ?? 1;
        if (! is_numeric($max) || (int) $max < 1 || (int) $max > 100000) {
            $this->fail('max_uses', 'Uses are 1 to 100000.');
        }
        if ($count < 1 || $count > 500) {
            $this->fail('count', 'Issue 1 to 500 at a time.');
        }
        $customer = ($in['customer_id'] ?? '') === '' ? null : (int) $in['customer_id'];
        if ($customer && (! Customer::where('id', $customer)->where('status', 'active')->exists() || $count > 1)) {
            $this->fail('customer_id', $count > 1 ? 'A voucher for one customer is issued one at a time.' : 'Choose an active customer.');
        }
        $campaign = trim((string) ($in['campaign'] ?? ''));
        if (mb_strlen($campaign) > 80) {
            $this->fail('campaign', 'The campaign name is too long.');
        }
        $custom = self::normalize((string) ($in['code'] ?? ''));
        if ($custom !== '' && ($count > 1 || ! preg_match('/^[A-Z0-9]{4,20}$/', $custom) || Voucher::where('code', $custom)->exists())) {
            $this->fail('code', 'A custom code is 4 to 20 letters or digits, unused, and for a single voucher.');
        }

        return DB::transaction(function () use ($by, $kind, $value, $pct, $min, $from, $to, $max, $customer, $campaign, $custom, $count) {
            $out = [];
            for ($i = 0; $i < $count; $i++) {
                $out[] = Voucher::create(['code' => $custom ?: $this->newCode(), 'kind' => $kind, 'value_cents' => $value, 'percent_bp' => $pct, 'min_spend_cents' => $min === '' ? 0 : (int) round((float) $min * 100),
                    'valid_from' => $from, 'valid_to' => $to, 'max_uses' => (int) $max, 'customer_id' => $customer, 'campaign' => $campaign ?: null, 'issued_by' => $by->id]);
            }
            Audit::record('voucher.issue', 'voucher', $out[0]->id, null, ['count' => $count, 'kind' => $kind, 'value_cents' => $value, 'percent_bp' => $pct, 'campaign' => $campaign ?: null]);

            return $out;
        });
    }

    public function void(User $by, Voucher $v, string $reason): Voucher
    {
        $this->need($by);
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $v, $reason) {
            $v = Voucher::lockForUpdate()->findOrFail($v->id);
            if ($v->status === 'void') {
                throw new ApiError('That voucher is already void.', 'BAD_STATE', 409);
            }
            $v->update(['status' => 'void', 'void_reason' => mb_substr(trim($reason), 0, 255)]);
            Audit::record('voucher.void', 'voucher', $v->id, ['status' => 'issued', 'uses' => $v->uses], ['status' => 'void'], $reason);

            return $v;
        });
    }

    /** What the voucher would take off an order, or why not. @return array{ok: bool, amount_cents?: int, code?: string, message?: string} */
    public function evaluate(Voucher $v, int $orderTotalCents, ?int $customerId = null, ?string $date = null): array
    {
        $date ??= now()->toDateString();
        $no = fn (string $code, string $msg) => ['ok' => false, 'code' => $code, 'message' => $msg];
        if ($v->status === 'void') {
            return $no('VOID', 'This voucher has been cancelled.');
        }
        if ($v->valid_from && $date < $v->valid_from->toDateString()) {
            return $no('NOT_YET', 'This voucher starts on '.$v->valid_from->toDateString().'.');
        }
        if ($v->valid_to && $date > $v->valid_to->toDateString()) {
            return $no('EXPIRED', 'This voucher expired on '.$v->valid_to->toDateString().'.');
        }
        if ($v->uses >= $v->max_uses) {
            return $no('USED', 'This voucher has been used.');
        }
        if ($v->customer_id) {
            $c = $customerId ? app(CustomerService::class)->resolve($customerId) : null;
            $owner = app(CustomerService::class)->resolve($v->customer_id);
            if (! $c || ! $owner || $c->id !== $owner->id) {
                return $no('WRONG_CUSTOMER', 'This voucher belongs to another customer.');
            }
        }
        if ($orderTotalCents < (int) $v->min_spend_cents) {
            return $no('MIN_SPEND', 'The order must be at least '.number_format($v->min_spend_cents / 100, 2).'.');
        }
        $amt = $v->kind === 'amount' ? (int) $v->value_cents : (int) round($orderTotalCents * $v->percent_bp / 10000);

        return ['ok' => true, 'amount_cents' => min($amt, $orderTotalCents)];
    }

    public function find(string $code): ?Voucher
    {
        return Voucher::where('code', self::normalize($code))->first();
    }

    /** @return array<string, mixed> */
    public function check(string $code, int $orderTotalCents, ?int $customerId = null): array
    {
        $v = $this->find($code);

        return $v ? $this->evaluate($v, $orderTotalCents, $customerId) : ['ok' => false, 'code' => 'UNKNOWN', 'message' => 'No such voucher.'];
    }

    /** @return array<string, mixed> */
    public function redeem(?Site $site, string $code, string $orderRef, int $orderTotalCents, string $key, ?int $customerId = null): array
    {
        if (mb_strlen($key) < 8 || mb_strlen($key) > 64 || mb_strlen($orderRef) > 40 || $orderTotalCents < 1) {
            throw new ApiError('order_total_cents, a key of 8 to 64 characters and a short order reference are needed.', 'INVALID', 422);
        }
        $done = VoucherRedemption::where('idempotency_key', $key)->first();
        if ($done) {
            return ['ok' => true, 'amount_cents' => (int) $done->amount_cents, 'redemption' => $done->id, 'repeat' => true, 'status' => $done->status];
        }
        $v0 = $this->find($code);
        if (! $v0) {
            return ['ok' => false, 'code' => 'UNKNOWN', 'message' => 'No such voucher.'];
        }
        try {
            return DB::transaction(function () use ($v0, $site, $orderRef, $orderTotalCents, $key, $customerId) {
                $v = Voucher::lockForUpdate()->findOrFail($v0->id);
                $e = $this->evaluate($v, $orderTotalCents, $customerId);
                if (! $e['ok']) {
                    return $e;
                }
                $r = VoucherRedemption::create(['voucher_id' => $v->id, 'idempotency_key' => $key, 'site_id' => $site?->id, 'order_ref' => $orderRef ?: null, 'order_total_cents' => $orderTotalCents, 'amount_cents' => $e['amount_cents']]);
                $v->increment('uses');
                Audit::record('voucher.redeem', 'voucher', $v->id, null, ['amount_cents' => $e['amount_cents'], 'order' => $orderRef], null, $site?->id);

                return ['ok' => true, 'amount_cents' => $e['amount_cents'], 'redemption' => $r->id];
            });
        } catch (UniqueConstraintViolationException) {
            $done = VoucherRedemption::where('idempotency_key', $key)->firstOrFail();

            return ['ok' => true, 'amount_cents' => (int) $done->amount_cents, 'redemption' => $done->id, 'repeat' => true, 'status' => $done->status];
        }
    }

    /** A voided order gives the use back, once. */
    public function reverse(?Site $site, ?User $by, string $key, string $reason): VoucherRedemption
    {
        if ($by) {
            $this->need($by);
        }
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($site, $key, $reason) {
            $r = VoucherRedemption::where('idempotency_key', $key)->lockForUpdate()->first() ?? throw new ApiError('No redemption with that key.', 'NOT_FOUND', 404);
            if ($r->status === 'reversed') {
                throw new ApiError('That redemption was already reversed.', 'BAD_STATE', 409);
            }
            $v = Voucher::lockForUpdate()->findOrFail($r->voucher_id);
            $r->update(['status' => 'reversed', 'reversed_reason' => mb_substr(trim($reason), 0, 255), 'reversed_at' => now()]);
            $v->update(['uses' => max(0, $v->uses - 1)]);
            Audit::record('voucher.reverse', 'voucher', $v->id, ['uses' => $v->uses + 1], ['uses' => $v->uses], $reason, $site?->id);

            return $r;
        });
    }

    public function csv(array $vouchers): string
    {
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, ['Code', 'Kind', 'Value', 'Min spend', 'Valid from', 'Valid to', 'Max uses', 'Campaign'], ',', '"', '\\');
        foreach ($vouchers as $v) {
            fputcsv($fh, [$v->code, $v->kind, $v->kind === 'amount' ? number_format($v->value_cents / 100, 2, '.', '') : ($v->percent_bp / 100).'%', number_format($v->min_spend_cents / 100, 2, '.', ''), $v->valid_from?->toDateString(), $v->valid_to?->toDateString(), $v->max_uses, $v->campaign], ',', '"', '\\');
        }
        rewind($fh);

        return (string) stream_get_contents($fh);
    }
}
