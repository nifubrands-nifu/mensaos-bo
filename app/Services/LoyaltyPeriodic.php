<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyCampaign;
use App\Models\LoyaltyLedger;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Campaign actions that run on a clock, not on an order: top up wallets (auto_topup) and zero out points (zero_out_points).
 * Run hourly. Each guest, campaign version, action and day has one key in loyalty_periodic_runs, so running twice never pays twice.
 * A failure is retried after the action's own wait (default 6 hours), up to three attempts, then reported once as an exception.
 */
class LoyaltyPeriodic
{
    public const MAX_ATTEMPTS = 3;

    /** @return array{done: int, failed: int, skipped: int} */
    public function run(?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy()->setTimezone(config('app.timezone') ?: 'UTC');
        $out = ['done' => 0, 'failed' => 0, 'skipped' => 0];
        $camps = LoyaltyCampaign::where('status', 'active')->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $now->toDateString()))->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $now->toDateString()))->get();
        foreach ($camps as $camp) {
            $site = $this->siteFor($camp);
            if (! $site) {
                continue;
            }
            foreach ((array) ($camp->definition['actions'] ?? []) as $i => $a) {
                if (! in_array($a['type'] ?? '', ['auto_topup', 'zero_out_points'], true) || ! $this->due($a, $now)) {
                    continue;
                }
                foreach (LoyaltyAccount::where('status', 'active')->get() as $acct) {
                    $c = Customer::find($acct->customer_id);
                    if (! $c || $c->status !== 'active') {
                        continue;
                    }
                    $r = $this->one($camp, $site, $c, $acct, $a, $i, $now);
                    $out[$r]++;
                }
            }
        }

        return $out;
    }

    /** Is this action's day and time reached today? Past the time on the right day counts, so an hourly run that was late still fires. */
    public function due(array $a, Carbon $now): bool
    {
        if ($now->format('H:i') < ($a['at'] ?? '00:00')) {
            return false;
        }
        $on = (int) ($a['on'] ?? 1);

        return match ($a['every'] ?? 'month') {
            'day' => true,
            'week' => $now->dayOfWeekIso === max(1, min(7, $on)),
            'year' => $now->month === 1 && $now->day === min($on, 31),
            default => $now->day === min($on, $now->daysInMonth),
        };
    }

    private function siteFor(LoyaltyCampaign $camp): ?Site
    {
        return ($camp->site_ids ? Site::whereIn('id', $camp->site_ids)->orderBy('id')->first() : ($camp->chain_id ? Site::where('chain_id', $camp->chain_id)->orderBy('id')->first() : null)) ?? Site::orderBy('id')->first();
    }

    /** @return 'done'|'failed'|'skipped' */
    private function one(LoyaltyCampaign $camp, Site $site, Customer $c, LoyaltyAccount $acct, array $a, int $i, Carbon $now): string
    {
        $key = "periodic:{$camp->id}:{$camp->version}:{$c->id}:{$a['type']}{$i}:".$now->toDateString();
        $row = DB::table('loyalty_periodic_runs')->where('run_key', $key)->first();
        if ($row && ($row->status === 'done' || $row->attempts >= self::MAX_ATTEMPTS || Carbon::parse($row->updated_at)->gt($now->copy()->subHours((int) ($a['retry_hours'] ?? 6))))) {
            return 'skipped';
        }
        [$ok] = app(LoyaltyCampaigns::class)->guestPasses($site, $c, (array) $camp->definition, $now);
        if (! $ok) {
            return 'skipped';
        }
        try {
            DB::transaction(function () use ($a, $site, $c, $acct, $camp, $key) {
                if ($a['type'] === 'auto_topup') {
                    $p = DB::table('wallet_programs')->where('code', $a['program'])->where('type', 'deposit')->where('status', 'active')->first();
                    if (! $p) {
                        throw new \RuntimeException('Wallet program '.$a['program'].' is not an active deposit program.');
                    }
                    $w = app(WalletService::class)->openAccount($p, $c);
                    app(WalletService::class)->topUp($w->id, (int) $a['amount'], $key, $site->id, null, 'Campaign: '.$camp->name, false, 'bonus');
                } else {
                    $bal = app(LoyaltyService::class)->balance($acct);
                    if ($bal > 0) {
                        LoyaltyLedger::create(['loyalty_account_id' => $acct->id, 'type' => 'expire', 'points' => -$bal, 'site_id' => $site->id, 'source_key' => $key, 'reference' => $camp->code, 'reason' => mb_substr('Zeroed by campaign: '.$camp->name, 0, 255)]);
                    }
                }
            });
            DB::table('loyalty_periodic_runs')->updateOrInsert(['run_key' => $key], ['campaign_id' => $camp->id, 'customer_id' => $c->id, 'action' => $a['type'], 'status' => 'done', 'attempts' => ($row->attempts ?? 0) + 1, 'error' => null, 'created_at' => $row->created_at ?? now(), 'updated_at' => now()]);

            return 'done';
        } catch (\Throwable $e) {
            $n = ($row->attempts ?? 0) + 1;
            DB::table('loyalty_periodic_runs')->updateOrInsert(['run_key' => $key], ['campaign_id' => $camp->id, 'customer_id' => $c->id, 'action' => $a['type'], 'status' => 'failed', 'attempts' => $n, 'error' => mb_substr($e->getMessage(), 0, 255), 'created_at' => $row->created_at ?? now(), 'updated_at' => now()]);
            if ($n >= self::MAX_ATTEMPTS) {
                report(new \RuntimeException("Campaign {$camp->code} {$a['type']} failed {$n} times for customer {$c->id}: ".$e->getMessage(), 0, $e));
            }

            return 'failed';
        }
    }
}
