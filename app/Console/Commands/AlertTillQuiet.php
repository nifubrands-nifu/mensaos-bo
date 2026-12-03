<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\Site;
use App\Services\Push\Notifier;
use Illuminate\Console\Command;

/**
 * Tells managers when a site's till stops reporting. One alert per outage (not one every few minutes), and sites that have been silent
 * for a whole day are left alone: they are switched off, not "quiet".
 */
class AlertTillQuiet extends Command
{
    protected $signature = 'alerts:till-quiet';

    protected $description = 'Send an alert when an active site has not been heard from for a while';

    public function handle(): int
    {
        $after = (int) config('backoffice.alerts.till_quiet_minutes', 20);
        $sent = 0;
        foreach (Site::where('is_active', true)->whereNotNull('last_seen_at')->get() as $site) {
            $key = 'alerted_quiet_'.$site->id;
            $seen = $site->last_seen_at;
            if ($seen->gt(now()->subMinutes($after)) || $seen->lt(now()->subDay())) {
                continue;
            }
            if (Setting::get($key) === $seen->toIso8601String()) {
                continue;                                        // already told about this outage
            }
            Setting::put($key, $seen->toIso8601String());
            Notifier::needsDecision('ops.view', $site->id, null, 'site.quiet', $site->name.' has gone quiet', 'Last heard from '.$seen->diffForHumans().'. Check the till and its internet.', ['type' => 'site', 'id' => $site->id]);
            $sent++;
        }
        $this->info("Alerts sent: $sent");

        return self::SUCCESS;
    }
}
