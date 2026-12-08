<?php

namespace App\Services;

use App\Models\DepositEntry;
use App\Models\Reservation;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deposits on online reservations. Rules decide what is asked (DepositRuleService); this holds the rest of the life:
 *   due -> paid (staff record what arrived) -> refund_due | forfeited -> refunded
 *   due -> lapsed (not paid in time: the table is released)      due -> waived (staff decide none is needed)
 * Money is only ever recorded, never moved, here: a person receives and returns it and writes it in the append-only ledger.
 * What was asked and the refund terms are copied onto the reservation, so a later rule change never changes an existing booking.
 */
class ReservationDeposits
{
    public const METHODS = ['cash' => 'Cash', 'card' => 'Card', 'mobile_money' => 'Mobile money', 'bank' => 'Bank transfer', 'other' => 'Other'];

    public const STATUSES = ['none' => 'No deposit', 'due' => 'Deposit due', 'paid' => 'Deposit paid', 'refund_due' => 'Refund due', 'refunded' => 'Refunded', 'forfeited' => 'Forfeited', 'waived' => 'Waived', 'lapsed' => 'Not paid'];

    /** The reservation fields for a new booking that must pay a deposit (empty when none is asked). @return array<string, mixed> */
    public function askFor(Site $site, Carbon $startsAt, int $party, ?int $venueId, bool $startHold, array $tableIds = []): array
    {
        $hit = app(DepositRuleService::class)->resolve($site, $startsAt, $party, $venueId);
        // Some sections and tables always ask for a set deposit (VIP). The guest pays the largest of: the rule, the section's deposit, and the chosen tables' deposits added up.
        $fixed = max((int) ($venueId ? \App\Models\Venue::whereKey($venueId)->value('deposit_cents') : 0),
            $tableIds ? (int) \App\Models\VenueTable::whereIn('id', $tableIds)->sum('deposit_cents') : 0);
        if (! $hit && $fixed < 1) {
            return [];
        }
        if (! $hit || $fixed > $hit['cents']) {
            $r = $hit['rule'] ?? new \App\Models\DepositRule(['name' => 'VIP table or section', 'refund_policy' => 'until', 'refund_hours' => 24, 'hold_hours' => 24]);
            $hit = ['rule' => $r, 'cents' => $fixed];
        }
        $r = $hit['rule'];
        $refundBy = match ($r->refund_policy) {
            'always' => null,
            'never' => $startsAt->copy()->subYears(10),
            default => $startsAt->copy()->subHours($r->refund_hours),
        };

        return ['deposit_cents' => $hit['cents'], 'deposit_status' => 'due', 'deposit_due_at' => $startHold ? now()->addHours($r->hold_hours) : null,
            'deposit_terms' => ['rule' => $r->name, 'policy' => $r->refund_policy, 'refund_hours' => $r->refund_hours, 'hold_hours' => $r->hold_hours, 'refund_by' => $refundBy?->toIso8601String()]];
    }

    /** What is held: received less refunded and forfeited. */
    public static function held(Reservation $r): int
    {
        $rows = DepositEntry::where('reservation_id', $r->id)->get(['type', 'amount_cents']);
        $sum = fn (string $t) => (int) $rows->where('type', $t)->sum('amount_cents');

        return $sum('received') - $sum('refund') - $sum('forfeit');
    }

    private function guard(User $by, Reservation $r): void
    {
        BookingService::need($by, 'bookings.finance');
        BookingService::scope($by, $r->site_id);
    }

    private function entry(Reservation $r, string $type, int $cents, ?string $method, ?string $ref, ?string $reason, ?int $actor, ?string $key): DepositEntry
    {
        return DepositEntry::create(['reservation_id' => $r->id, 'site_id' => $r->site_id, 'type' => $type, 'amount_cents' => $cents, 'method' => $method, 'reference' => $ref, 'reason' => $reason, 'actor_id' => $actor,
            'request_key' => $key ? mb_substr($key, 0, 64) : null]);
    }

    /** Someone paid. Amount is in cents. A repeat with the same key does nothing. */
    public function receive(User $by, Reservation $r, int $cents, string $method, ?string $reference, ?string $key = null): Reservation
    {
        $this->guard($by, $r);
        if ($key && DepositEntry::where('request_key', mb_substr($key, 0, 64))->exists()) {
            return $r->refresh();
        }
        if (! isset(self::METHODS[$method])) {
            throw ValidationException::withMessages(['method' => 'Choose how it was paid.']);
        }
        $reference = trim((string) $reference);
        if ($method !== 'cash' && mb_strlen($reference) < 3) {
            throw ValidationException::withMessages(['reference' => 'Enter the payment reference.']);
        }
        if ($cents <= 0 || $cents > 100_000_000) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount above zero.']);
        }

        return DB::transaction(function () use ($by, $r, $cents, $method, $reference, $key) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if (! in_array($r->status, ['requested', 'confirmed', 'seated'], true)) {
                throw new ApiError('A deposit can only be recorded on a live reservation.', 'BAD_STATE', 409);
            }
            if (! in_array($r->deposit_status, ['due', 'paid', 'none'], true)) {
                throw new ApiError('This reservation\'s deposit is already '.strtolower(self::STATUSES[$r->deposit_status] ?? $r->deposit_status).'.', 'BAD_STATE', 409);
            }
            $this->entry($r, 'received', $cents, $method, $reference ?: null, null, $by->id, $key);
            $held = self::held($r);
            $paid = $r->deposit_cents > 0 ? $held >= $r->deposit_cents : $held > 0;
            $r->update(['deposit_status' => $paid ? 'paid' : 'due', 'deposit_due_at' => $paid ? null : $r->deposit_due_at]);
            Audit::record('deposit.received', 'reservation', $r->id, null, ['cents' => $cents, 'method' => $method, 'reference' => $reference ?: null, 'held' => $held, 'status' => $r->deposit_status], null, $r->site_id, $by->id);
            if ($paid && $r->source === 'online') {
                app(GuestMessageService::class)->queue($r, 'deposit_received');
            }

            return $r;
        });
    }

    public function waive(User $by, Reservation $r, string $reason): Reservation
    {
        $this->guard($by, $r);
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Say why no deposit is needed.']);
        }

        return DB::transaction(function () use ($by, $r, $reason) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if ($r->deposit_status !== 'due' || ! in_array($r->status, ['requested', 'confirmed'], true)) {
                throw new ApiError('Only a deposit that is still due on a live reservation can be waived.', 'BAD_STATE', 409);
            }
            $this->entry($r, 'waive', $r->deposit_cents, null, null, mb_substr($reason, 0, 255), $by->id, null);
            $r->update(['deposit_status' => 'waived', 'deposit_due_at' => null]);
            Audit::record('deposit.waived', 'reservation', $r->id, ['status' => 'due'], ['status' => 'waived'], $reason, $r->site_id, $by->id);

            return $r;
        });
    }

    /** Money went back to the guest. Defaults to everything held. */
    public function refund(User $by, Reservation $r, ?int $cents, string $method, ?string $reference, string $reason, ?string $key = null): Reservation
    {
        $this->guard($by, $r);
        if ($key && DepositEntry::where('request_key', mb_substr($key, 0, 64))->exists()) {
            return $r->refresh();
        }
        if (! isset(self::METHODS[$method]) || mb_strlen(trim($reason)) < 3 || ($method !== 'cash' && mb_strlen(trim((string) $reference)) < 3)) {
            throw ValidationException::withMessages(['reason' => 'Say how it was returned (with a reference unless cash) and why.']);
        }

        return DB::transaction(function () use ($by, $r, $cents, $method, $reference, $reason, $key) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            $held = self::held($r);
            $cents ??= $held;
            if ($held <= 0 || $cents <= 0 || $cents > $held) {
                throw ValidationException::withMessages(['amount' => 'There is '.number_format($held / 100, 2).' held; refund up to that.']);
            }
            if (! in_array($r->deposit_status, ['refund_due', 'paid', 'forfeited'], true)) {
                throw new ApiError('There is no deposit to refund on this reservation.', 'BAD_STATE', 409);
            }
            $this->entry($r, 'refund', $cents, $method, $reference ? trim($reference) : null, mb_substr(trim($reason), 0, 255), $by->id, $key);
            $left = self::held($r);
            $r->update(['deposit_status' => $left <= 0 ? 'refunded' : $r->deposit_status]);
            Audit::record('deposit.refunded', 'reservation', $r->id, null, ['cents' => $cents, 'left' => $left, 'method' => $method], $reason, $r->site_id, $by->id);

            return $r;
        });
    }

    /** The house keeps the deposit (a no-show, a late cancellation, or a manager's decision). */
    public function forfeit(User $by, Reservation $r, string $reason): Reservation
    {
        $this->guard($by, $r);
        if (mb_strlen(trim($reason)) < 3) {
            throw ValidationException::withMessages(['reason' => 'Say why the deposit is kept.']);
        }

        return DB::transaction(function () use ($by, $r, $reason) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            $held = self::held($r);
            if ($held <= 0 || ! in_array($r->deposit_status, ['paid', 'refund_due'], true)) {
                throw new ApiError('There is no deposit held to keep.', 'BAD_STATE', 409);
            }
            $this->entry($r, 'forfeit', $held, null, null, mb_substr(trim($reason), 0, 255), $by->id, null);
            $r->update(['deposit_status' => 'forfeited']);
            Audit::record('deposit.forfeited', 'reservation', $r->id, null, ['cents' => $held], $reason, $r->site_id, $by->id);

            return $r;
        });
    }

    /**
     * A reservation ended (cancelled or no-show). Unpaid holds lapse; a paid deposit is refundable or kept by the terms it was booked under.
     * The house cancelling is always refundable. Called inside the transition's transaction.
     */
    public function settleOnEnd(Reservation $r, string $to, bool $byHouse): void
    {
        if (in_array($r->deposit_status, ['none', 'refunded', 'forfeited', 'waived', 'lapsed', 'refund_due'], true)) {
            return;
        }
        if ($r->deposit_status === 'due') {
            if (self::held($r) <= 0) {
                $r->update(['deposit_status' => 'lapsed', 'deposit_due_at' => null]);

                return;
            }
        }
        $held = self::held($r);
        if ($held <= 0) {
            return;
        }
        $terms = (array) $r->deposit_terms;
        $refundable = match (true) {
            $to === 'no_show' => false,
            $byHouse => true,
            ($terms['policy'] ?? 'until') === 'always' => true,
            ($terms['policy'] ?? 'until') === 'never' => false,
            default => ! empty($terms['refund_by']) && now()->lte(Carbon::parse($terms['refund_by'])),
        };
        if ($refundable) {
            $r->update(['deposit_status' => 'refund_due']);
            Audit::record('deposit.refund_due', 'reservation', $r->id, null, ['held' => $held, 'because' => $to], null, $r->site_id, null);
        } else {
            $this->entry($r, 'forfeit', $held, null, null, $to === 'no_show' ? 'No-show' : 'Cancelled after refunds closed', null, null);
            $r->update(['deposit_status' => 'forfeited']);
            Audit::record('deposit.forfeited', 'reservation', $r->id, null, ['cents' => $held, 'because' => $to], null, $r->site_id, null);
        }
    }

    /** Releases tables whose deposit was not paid in time. @return int released */
    public function expireUnpaid(): int
    {
        $n = 0;
        foreach (Reservation::where('deposit_status', 'due')->whereNotNull('deposit_due_at')->where('deposit_due_at', '<', now())->whereIn('status', ['requested', 'confirmed'])->limit(200)->get() as $r) {
            try {
                if (self::held($r) > 0) {
                    continue;                                                   // part paid: a person decides
                }
                app(BookingService::class)->cancelBy($r, 'Deposit not received in time');
                $n++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $n;
    }
}
