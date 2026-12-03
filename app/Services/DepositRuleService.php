<?php

namespace App\Services;

use App\Models\DepositRule;
use App\Models\Site;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Which deposit (if any) an online booking must pay. Rules are chosen by weekday, date range, time of day, area (venue) and party size;
 * the highest priority matching rule wins, then the most specific, and a winning rule with amount 0 means "no deposit here".
 * What was asked is copied onto the reservation at booking time, so editing a rule never changes a booking that already exists.
 */
class DepositRuleService
{
    public const MODES = ['per_guest' => 'Per guest', 'flat' => 'Flat amount per booking'];

    public const POLICIES = ['always' => 'Always refundable', 'until' => 'Refundable until some hours before', 'never' => 'Never refundable'];

    public function save(User $by, Site $site, ?DepositRule $rule, array $in): DepositRule
    {
        BookingService::need($by, 'bookings.setup');
        BookingService::scope($by, $site->id);
        if ($rule && $rule->site_id !== $site->id) {
            throw new \App\Support\ApiError('That rule belongs to another site.', 'FORBIDDEN', 403);
        }
        $err = [];
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $err['name'] = 'Give the rule a name (up to 80 characters).';
        }
        $int = function (string $k, string $label, int $min, int $max, bool $nullable = false) use ($in, &$err) {
            $v = $in[$k] ?? null;
            if ($nullable && ($v === null || $v === '')) {
                return null;
            }
            if (! is_numeric($v) || (string) (int) $v !== (string) $v || (int) $v < $min || (int) $v > $max) {
                $err[$k] = "$label must be a whole number from $min to $max.";

                return $min;
            }

            return (int) $v;
        };
        $mode = (string) ($in['mode'] ?? '');
        isset(self::MODES[$mode]) || $err['mode'] = 'Choose per guest or a flat amount.';
        $policy = (string) ($in['refund_policy'] ?? '');
        isset(self::POLICIES[$policy]) || $err['refund_policy'] = 'Choose a refund policy.';
        $money = function (string $k, bool $zero) use ($in, &$err) {
            try {
                return BookingService::cents($in[$k] ?? '', $k, $zero);
            } catch (\Illuminate\Validation\ValidationException $e) {
                $err[$k] = collect($e->errors())->flatten()->first();   // keep going: every problem is reported at once

                return 0;
            }
        };
        $amount = $money('amount', true);
        $max = ($in['max_amount'] ?? '') === '' ? null : $money('max_amount', false);
        $time = function (string $k) use ($in, &$err) {
            $v = trim((string) ($in[$k] ?? ''));
            if ($v === '') {
                return null;
            }
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
                $err[$k] = 'Use a time like 18:30.';

                return null;
            }

            return $v;
        };
        $from = $time('time_from');
        $to = $time('time_to');
        if ($from && $to && $from >= $to) {
            $err['time_to'] = 'The end time must be after the start time.';
        }
        $d1 = $this->date($in['date_from'] ?? '', 'date_from', $err);
        $d2 = $this->date($in['date_to'] ?? '', 'date_to', $err);
        if ($d1 && $d2 && $d2->lt($d1)) {
            $err['date_to'] = 'The last day cannot be before the first day.';
        }
        $weekdays = array_values(array_unique(array_filter(array_map('intval', (array) ($in['weekdays'] ?? [])), fn ($d) => $d >= 0 && $d <= 6)));
        $venueId = ($in['venue_id'] ?? '') === '' ? null : (int) $in['venue_id'];
        if ($venueId && ! Venue::where('id', $venueId)->where('site_id', $site->id)->exists()) {
            $err['venue_id'] = 'Choose an area at this site.';
        }
        $minParty = $int('min_party', 'Smallest party', 1, 500);
        $maxParty = $int('max_party', 'Largest party', 1, 500, true);
        if ($maxParty !== null && $maxParty < $minParty) {
            $err['max_party'] = 'The largest party cannot be below the smallest.';
        }
        $data = ['name' => $name, 'is_active' => filter_var($in['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN), 'priority' => $int('priority', 'Priority', 0, 1000), 'weekdays' => $weekdays ?: null,
            'date_from' => $d1?->toDateString(), 'date_to' => $d2?->toDateString(), 'time_from' => $from, 'time_to' => $to, 'venue_id' => $venueId, 'min_party' => $minParty, 'max_party' => $maxParty,
            'mode' => $mode, 'amount_cents' => $amount, 'max_cents' => $max, 'hold_hours' => $int('hold_hours', 'Time to pay', 1, 720), 'refund_policy' => $policy, 'refund_hours' => $int('refund_hours', 'Refund closes', 0, 720)];
        if ($err) {
            throw ValidationException::withMessages($err);
        }
        $before = $rule?->only(array_keys($data));
        $rule = $rule ? tap($rule)->update($data) : DepositRule::create($data + ['site_id' => $site->id]);
        Audit::record($before ? 'deposit_rule.update' : 'deposit_rule.create', 'deposit_rule', $rule->id, $before, $data, null, $site->id);

        return $rule;
    }

    public function delete(User $by, DepositRule $rule): void
    {
        BookingService::need($by, 'bookings.setup');
        BookingService::scope($by, $rule->site_id);
        Audit::record('deposit_rule.delete', 'deposit_rule', $rule->id, $rule->only(['name', 'amount_cents', 'mode']), null, null, $rule->site_id);
        $rule->delete();                                                   // bookings keep their own copy of what was asked
    }

    private function date(mixed $v, string $k, array &$err): ?Carbon
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            $err[$k] = 'Enter a date.';

            return null;
        }

        return Carbon::parse($v);
    }

    /** @return array{rule: DepositRule, cents: int}|null the rule that applies, or null when no deposit is asked */
    public function resolve(Site $site, Carbon $startsAt, int $party, ?int $venueId): ?array
    {
        $local = $startsAt->copy()->setTimezone($site->timezone ?: 'UTC');
        $hm = $local->format('H:i');
        $day = $local->toDateString();
        $best = null;
        foreach (DepositRule::where('site_id', $site->id)->where('is_active', true)->get() as $r) {
            if ($r->weekdays && ! in_array($local->dayOfWeek, $r->weekdays, true)) {
                continue;
            }
            if (($r->date_from && $day < $r->date_from->toDateString()) || ($r->date_to && $day > $r->date_to->toDateString())) {
                continue;
            }
            if (($r->time_from && $hm < $r->time_from) || ($r->time_to && $hm > $r->time_to)) {
                continue;
            }
            if ($r->venue_id && $r->venue_id !== $venueId) {
                continue;
            }
            if ($party < $r->min_party || ($r->max_party && $party > $r->max_party)) {
                continue;
            }
            $specific = (int) (bool) $r->weekdays + (int) (bool) ($r->date_from || $r->date_to) + (int) (bool) ($r->time_from || $r->time_to) + (int) (bool) $r->venue_id + (int) ($r->min_party > 1 || $r->max_party);
            $rank = [$r->priority, $specific, $r->id];
            if (! $best || $rank > $best[0]) {
                $best = [$rank, $r];
            }
        }
        if (! $best) {
            return null;
        }
        $r = $best[1];
        $cents = $r->mode === 'flat' ? $r->amount_cents : $r->amount_cents * $party;
        if ($r->max_cents !== null) {
            $cents = min($cents, $r->max_cents);
        }

        return $cents > 0 ? ['rule' => $r, 'cents' => $cents] : null;
    }

    /** One line a person can read: "Fri–Sat, 18:00–22:00, Terrace, parties of 6+: KES 500 per guest (max KES 5,000)". */
    public static function describe(DepositRule $r, string $currency = 'KES'): string
    {
        $days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        $parts = [];
        $parts[] = $r->weekdays ? implode(', ', array_map(fn ($d) => $days[$d], $r->weekdays)) : 'Every day';
        if ($r->date_from || $r->date_to) {
            $parts[] = ($r->date_from?->toDateString() ?? '…').' to '.($r->date_to?->toDateString() ?? '…');
        }
        if ($r->time_from || $r->time_to) {
            $parts[] = ($r->time_from ?? '00:00').'–'.($r->time_to ?? '24:00');
        }
        $parts[] = $r->venue_id ? (Venue::find($r->venue_id)?->name ?? 'one area') : 'all areas';
        if ($r->min_party > 1 || $r->max_party) {
            $parts[] = 'parties of '.$r->min_party.($r->max_party ? '–'.$r->max_party : '+');
        }
        $amt = $r->amount_cents === 0 ? 'no deposit' : $currency.' '.number_format($r->amount_cents / 100, 2).($r->mode === 'per_guest' ? ' per guest' : ' per booking').($r->max_cents ? ' (max '.number_format($r->max_cents / 100, 2).')' : '');

        return implode(', ', $parts).': '.$amt;
    }
}
