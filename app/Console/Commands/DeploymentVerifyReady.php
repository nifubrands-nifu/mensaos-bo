<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\User;
use App\Services\LicenseGate;
use App\Support\LicenseVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Used by the MensaOS Admin portal after a deployment: is this installation really ready? Exit code 1 when any mandatory check fails.
 * Each check looks at the real thing (a query, the signed licence, the migrations table), not at whether a row exists.
 */
class DeploymentVerifyReady extends Command
{
    protected $signature = 'deployment:verify-ready {--json : Print the result as JSON}';

    protected $description = 'Check that this installation is ready for customers (application, database, migrations, owner, licence, storage)';

    public function handle(): int
    {
        $checks = [];
        $checks['application'] = app()->isProduction() && ! config('app.debug') && str_starts_with((string) config('app.key'), 'base64:') && str_starts_with((string) config('app.url'), 'https://');
        $checks['database'] = $this->safe(fn () => (bool) DB::select('select 1'));
        $checks['migrations'] = $this->safe(function () {
            $files = array_keys(app('migrator')->getMigrationFiles(database_path('migrations')));
            $ran = DB::table('migrations')->pluck('migration')->all();

            return $files !== [] && array_diff($files, $ran) === [];
        });
        $checks['owner'] = $this->safe(fn () => User::where('role', 'owner')->where('is_active', true)->exists());
        $checks['licence'] = $this->safe(function () {
            $st = Setting::get('license') ?: [];
            if (! empty($st['remote_block']) || empty($st['token'])) {
                return false;
            }
            $r = LicenseVerifier::check((string) $st['token'], (string) config('backoffice.license.public_key'));

            return $r['state'] === 'valid' && LicenseRefresh::boundToThisHost($r['payload'] ?? []);
        });
        $checks['deployment'] = str_starts_with((string) config('backoffice.license.admin_url'), 'https://') && strlen((string) config('backoffice.license.deployment_token')) > 20 && LicenseGate::required();
        $checks['storage'] = is_writable(storage_path('app')) && is_writable(storage_path('logs')) && is_writable(storage_path('framework/cache')) && is_writable(base_path('bootstrap/cache'));
        $ready = ! in_array(false, $checks, true);

        if ($this->option('json')) {
            $this->line((string) json_encode(['ready' => $ready, 'checks' => $checks]));
        } else {
            foreach ($checks as $k => $ok) {
                $ok ? $this->info("  ok    $k") : $this->error("  FAIL  $k");
            }
            $this->line($ready ? 'Ready.' : 'Not ready.');
        }

        return $ready ? self::SUCCESS : self::FAILURE;
    }

    private function safe(callable $f): bool
    {
        try {
            return (bool) $f();
        } catch (Throwable) {
            return false;
        }
    }
}
