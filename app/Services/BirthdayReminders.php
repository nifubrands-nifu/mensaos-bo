<?php

namespace App\Services;

use App\Mail\StaffNoticeMail;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\Site;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** The store's birthday list: every N days (1 to 45) the manager is emailed the guests served here whose birthday falls in the next days_ahead days. */
class BirthdayReminders
{
    public function save(Site $site, array $in): object
    {
        $interval = (int) ($in['interval_days'] ?? 7);
        $ahead = (int) ($in['days_ahead'] ?? 7);
        if ($interval < 1 || $interval > 45 || $ahead < 1 || $ahead > 45) {
            throw new ApiError('Days must be between 1 and 45.', 'VALIDATION_FAILED', 422);
        }
        $to = trim((string) ($in['recipient'] ?? ''));
        if (! empty($in['enabled']) && ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new ApiError('Give an email address for the reminder.', 'VALIDATION_FAILED', 422);
        }
        $row = DB::table('birthday_reminders')->where('site_id', $site->id)->first();
        DB::table('birthday_reminders')->updateOrInsert(['site_id' => $site->id], ['enabled' => ! empty($in['enabled']), 'interval_days' => $interval, 'days_ahead' => $ahead, 'recipient' => $to ?: null,
            'next_on' => ! empty($in['enabled']) ? ($row->next_on ?? now()->toDateString()) : null, 'updated_at' => now(), 'created_at' => $row->created_at ?? now()]);

        return DB::table('birthday_reminders')->where('site_id', $site->id)->first();
    }

    /** @return list<array{name: string, on: string}> */
    public function upcoming(Site $site, int $daysAhead, ?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->setTimezone($site->timezone ?: 'UTC')->startOfDay();
        $served = Sale::where('site_id', $site->id)->whereNotNull('customer_id')->distinct()->pluck('customer_id');
        $out = [];
        foreach (Customer::whereIn('id', $served)->where('status', 'active')->whereNotNull('birthday')->get() as $c) {
            $d = Carbon::create($today->year, $c->birthday->month, min($c->birthday->day, Carbon::create($today->year, $c->birthday->month, 1)->daysInMonth), 0, 0, 0, $today->getTimezone());
            $d->lt($today) && $d->addYear();
            if ($today->diffInDays($d) <= $daysAhead) {
                $out[] = ['name' => $c->display_name, 'on' => $d->format('D j M'), 'sort' => $d->timestamp];
            }
        }
        usort($out, fn ($a, $b) => $a['sort'] <=> $b['sort']);

        return array_map(fn ($x) => ['name' => $x['name'], 'on' => $x['on']], $out);
    }

    public function send(Site $site, object $cfg, bool $test = false): int
    {
        $list = $this->upcoming($site, (int) $cfg->days_ahead);
        $body = $list ? "Birthdays at {$site->name} in the next {$cfg->days_ahead} days:\n\n".implode("\n", array_map(fn ($x) => $x['on'].'  '.$x['name'], $list)) : "No guest birthdays at {$site->name} in the next {$cfg->days_ahead} days.";
        Mail::to($cfg->recipient)->send(new StaffNoticeMail(($test ? 'TEST: ' : '').'Upcoming guest birthdays', $body));

        return count($list);
    }

    /** Daily: sends each due store's list, then books the next send. Safe to run again the same day. @return int stores emailed */
    public function runDue(?Carbon $now = null): int
    {
        $today = ($now ?? now())->toDateString();
        $n = 0;
        foreach (DB::table('birthday_reminders')->where('enabled', true)->whereNotNull('recipient')->whereDate('next_on', '<=', $today)->get() as $cfg) {
            $site = Site::find($cfg->site_id);
            if (! $site) {
                continue;
            }
            $claimed = DB::table('birthday_reminders')->where('id', $cfg->id)->whereDate('next_on', '<=', $today)->update(['next_on' => Carbon::parse($today)->addDays((int) $cfg->interval_days)->toDateString(), 'updated_at' => now()]);
            if ($claimed) {
                try {
                    $this->send($site, $cfg);
                    $n++;
                } catch (\Throwable $e) {
                    report($e);
                    DB::table('birthday_reminders')->where('id', $cfg->id)->update(['next_on' => $today]);   // try again on the next run
                }
            }
        }

        return $n;
    }
}
