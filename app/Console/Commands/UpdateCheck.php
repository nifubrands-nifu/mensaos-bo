<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Asks the MensaOS Admin portal whether this installation is up to date, and keeps the answer for the banner. Offline is fine. */
class UpdateCheck extends Command
{
    protected $signature = 'update:check';

    protected $description = 'Ask the MensaOS Admin portal whether this version is current';

    public function handle(): int
    {
        $url = rtrim((string) config('backoffice.license.admin_url'), '/');
        $token = (string) config('backoffice.license.deployment_token');
        if ($url === '' || $token === '') {
            $this->warn('Set BO_ADMIN_URL and ADMIN_DEPLOYMENT_TOKEN first.');

            return self::FAILURE;
        }
        try {
            $res = Http::withToken($token)->withHeaders(['X-App-Version' => (string) config('backoffice.ops.version', '0')])->acceptJson()->timeout(15)->get($url.'/api/v1/update');
        } catch (Throwable) {
            $this->warn('Could not reach the portal; keeping what we knew.');

            return self::SUCCESS;
        }
        if (! $res->successful() || ! $res->json('ok')) {
            $this->warn('Unexpected answer: '.$res->status());

            return self::FAILURE;
        }
        $state = (string) $res->json('state');
        if (! in_array($state, ['current', 'update_available', 'update_due', 'update_required', 'unknown'], true)) {
            $state = 'unknown';
        }
        try {   // the newest versions of Back Office and POS, so tills can be told about theirs
            $v = Http::withToken($token)->withHeaders(['X-App-Version' => (string) config('backoffice.ops.version', '0')])->acceptJson()->timeout(15)->get($url.'/api/v1/versions');
            if ($v->successful() && $v->json('ok') && is_array($v->json('versions'))) {
                \App\Services\VersionInfo::store($v->json('versions'));
            }
        } catch (Throwable) {
            // keep the versions we already know
        }
        Setting::put('update', ['state' => $state, 'offered' => $res->json('offered.version'), 'required_by' => $res->json('required_by'), 'checked_at' => now()->toIso8601String()]);
        $this->info("State: $state");

        return self::SUCCESS;
    }
}
