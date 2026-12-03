<?php

namespace App\Services\Ops;

use App\Models\Integration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Generic driver: POST {base_url}/{action} with a JSON body, the idempotency key and a bearer credential. Real adapters replace it by binding IntegrationDriver. */
class HttpJsonDriver implements IntegrationDriver
{
    public function execute(Integration $i, string $action, array $payload, array $secrets, string $idempotencyKey): array
    {
        $url = rtrim((string) ($i->settings['base_url'] ?? ''), '/').'/'.rawurlencode($action);
        $this->guardUrl($url);
        $token = (string) (reset($secrets) ?: '');
        try {
            $res = Http::timeout(max(1, (int) $i->timeout_seconds))->acceptJson()->withToken($token)->withHeaders(['Idempotency-Key' => $idempotencyKey])->post($url, $payload);
        } catch (ConnectionException $e) {
            throw new IntegrationTransportError('The service could not be reached.');
        }
        if ($res->serverError() || $res->status() === 429 || $res->status() === 408) {
            throw new IntegrationTransportError('The service answered '.$res->status().'.');
        }
        if ($res->clientError()) {
            throw new IntegrationDecline((string) ($res->json('message') ?: 'The service refused the request ('.$res->status().').'), 'HTTP_'.$res->status());
        }

        return ['ref' => (string) ($res->json('id') ?? $res->json('reference') ?? ''), 'message' => 'OK'];
    }

    public function ping(Integration $i, array $secrets): array
    {
        $url = (string) ($i->settings['base_url'] ?? '');
        if ($url === '') {
            return ['ok' => true, 'message' => 'Settings and credentials are complete. No address to call.'];
        }
        $this->guardUrl($url);
        try {
            $res = Http::timeout(max(1, (int) $i->timeout_seconds))->get($url);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'message' => 'The service could not be reached.'];
        }

        return $res->serverError() ? ['ok' => false, 'message' => 'The service answered '.$res->status().'.'] : ['ok' => true, 'message' => 'The service answered '.$res->status().'.'];
    }

    /** Only https, and never a private, loopback or link-local address (server-side request forgery guard). */
    public static function guardUrl(string $url): void
    {
        $p = parse_url($url);
        if (! $p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user'])) {
            throw new IntegrationDecline('The address must be an https address.', 'BAD_URL');
        }
        $host = strtolower($p['host']);
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (! $ips && ! app()->runningUnitTests()) {
            throw new IntegrationDecline('That address could not be found.', 'BAD_URL');
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new IntegrationDecline('That address points inside a private network and is not allowed.', 'BAD_URL');
            }
        }
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new IntegrationDecline('That address is not allowed.', 'BAD_URL');
        }
    }
}
