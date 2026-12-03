<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Support\LicenseVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Asks the MensaOS Admin portal for this installation's current licence and keeps it. Offline is fine: the stored licence keeps working until it ends. */
class LicenseRefresh extends Command
{
    protected $signature = 'license:refresh {--required : First-time activation: fail unless a valid licence for this installation is fetched and verified}';

    protected $description = 'Fetch the current licence from the MensaOS Admin portal';

    public function handle(): int
    {
        $url = rtrim((string) config('backoffice.license.admin_url'), '/');
        $token = (string) config('backoffice.license.deployment_token');
        if ($url === '' || $token === '') {
            $this->warn('Set BO_ADMIN_URL and ADMIN_DEPLOYMENT_TOKEN first.');

            return self::FAILURE;
        }
        $required = (bool) $this->option('required');
        $st = Setting::get('license') ?: [];
        try {
            $res = Http::withToken($token)->withHeaders(['X-App-Version' => (string) config('backoffice.ops.version', '0')])->acceptJson()->timeout(15)->get($url.'/api/v1/license');
        } catch (Throwable $e) {
            Setting::put('license', ['last_error' => 'The MensaOS Admin portal could not be reached.'] + $st);
            if ($required) {
                $this->error('The MensaOS Admin portal could not be reached.');

                return self::FAILURE;
            }
            $this->warn('Could not reach the portal; keeping the licence on file.');

            return self::SUCCESS;
        }
        $code = (string) $res->json('code');
        if ($res->successful() && $res->json('ok')) {
            $lic = (string) $res->json('license');
            $chk = LicenseVerifier::check($lic, (string) config('backoffice.license.public_key'));
            if ($required && ($chk['state'] !== 'valid' || ! self::boundToThisHost($chk['payload'] ?? []))) {
                $this->error('The licence is '.($chk['state'] === 'valid' ? 'issued for another installation' : $chk['state']).'; not accepted.');

                return self::FAILURE;
            }
            if ($chk['state'] === 'invalid') {
                Setting::put('license', ['last_error' => 'The portal sent a licence that does not verify with our public key.'] + $st);
                $this->error('Licence did not verify; kept the old one.');

                return self::FAILURE;
            }
            Setting::put('license', ['token' => $lic, 'checked_at' => now()->toIso8601String(), 'last_error' => null, 'remote_block' => false]);
            $this->info('Licence updated.');

            return self::SUCCESS;
        }
        if ($required) {
            $this->error($code === 'NO_LICENSE' ? 'No licence has been issued for this installation yet.' : 'The portal refused: '.($code ?: $res->status()).'.');

            return self::FAILURE;
        }
        if (in_array($code, ['SUSPENDED', 'NO_LICENSE'], true)) {
            Setting::put('license', ['remote_block' => true, 'checked_at' => now()->toIso8601String(), 'last_error' => $code] + $st);
            $this->warn("The portal says: $code");

            return self::SUCCESS;
        }
        Setting::put('license', ['last_error' => 'The portal answered '.$res->status().'.'] + $st);
        $this->warn('Unexpected answer: '.$res->status());

        return self::FAILURE;
    }

    /** A licence names the hostname it was issued for; one for another host is not ours. */
    public static function boundToThisHost(array $payload): bool
    {
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $host !== '' && strtolower((string) ($payload['host'] ?? '')) === $host;
    }
}
