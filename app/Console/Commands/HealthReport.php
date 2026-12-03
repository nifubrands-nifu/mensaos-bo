<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\Terminal;
use App\Services\LicenseGate;
use App\Services\Ops\HealthService;
use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends the MensaOS Admin portal a summary of how this installation is doing: check statuses, how many sites and tills, the version and
 * licence state. Counts and statuses only; no sales, customers or staff. If the portal cannot be reached, it tries again next hour.
 */
class HealthReport extends Command
{
    protected $signature = 'health:report {--show : Print the summary instead of sending it}';

    protected $description = 'Report this installation\'s health to the MensaOS Admin portal';

    public function handle(HealthService $health): int
    {
        $rep = $health->report();
        $stale = now()->subMinutes((int) config('backoffice.ops.terminal_stale_minutes'));
        $terminals = Terminal::all();
        $body = [
            'status' => $rep['status'],
            'checks' => array_map(fn ($c) => ['key' => (string) $c['key'], 'status' => (string) $c['status'], 'detail' => mb_substr((string) $c['detail'], 0, 300)], $rep['checks']),
            'counts' => ['sites' => Site::count(), 'terminals' => $terminals->count(), 'terminals_quiet' => $terminals->filter(fn ($t) => ! $t->last_seen_at || $t->last_seen_at->lt($stale))->count()],
            'version' => (string) config('backoffice.ops.version', ''),
            'license_state' => LicenseGate::status()['state'],
            'update_state' => (Setting::get('update') ?: [])['state'] ?? null,
            'pos_versions' => $terminals->filter(fn ($t) => $t->app_version)->map(fn ($t) => ['terminal' => (string) $t->code, 'version' => (string) $t->app_version])->values()->all(),
        ];
        if ($this->option('show')) {
            $this->line(json_encode($body, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }
        $url = rtrim((string) config('backoffice.license.admin_url'), '/');
        $token = (string) config('backoffice.license.deployment_token');
        if ($url === '' || $token === '') {
            $this->warn('Set BO_ADMIN_URL and ADMIN_DEPLOYMENT_TOKEN first.');

            return self::FAILURE;
        }
        try {
            $res = Http::withToken($token)->acceptJson()->timeout(15)->post($url.'/api/v1/health', $body);
        } catch (Throwable) {
            $this->warn('Could not reach the portal; will try again.');

            return self::SUCCESS;
        }
        if (! $res->successful()) {
            $this->warn('The portal refused the report: '.$res->status());

            return self::FAILURE;
        }
        $this->info('Reported: '.$rep['status']);

        return self::SUCCESS;
    }
}
