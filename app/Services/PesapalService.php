<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Card payments through Pesapal (API v3). The buyer is sent to Pesapal's own payment page, so card details never touch this system.
 * Pesapal tells us about a result by calling the IPN address, but that call is only a nudge: the result is always read back from Pesapal
 * (GetTransactionStatus) with our own keys before an order is treated as paid.
 */
class PesapalService
{
    private const KEY = 'pesapal';

    private function raw(): array
    {
        return Setting::get(self::KEY) ?: [];
    }

    /** @return array<string, mixed> never includes the secrets */
    public function settings(): array
    {
        $s = $this->raw();

        return ['enabled' => (bool) ($s['enabled'] ?? false), 'environment' => ($s['environment'] ?? 'sandbox') === 'live' ? 'live' : 'sandbox', 'has_keys' => ! empty($s['consumer_key']) && ! empty($s['consumer_secret']),
            'ipn_id' => (string) ($s['ipn_id'] ?? ''), 'ipn_url' => (string) ($s['ipn_url'] ?? ''), 'registered_note' => $s['registered_note'] ?? null, 'hook_token' => (string) ($s['hook_token'] ?? '')];
    }

    public function ready(): bool
    {
        $c = $this->settings();

        return $c['enabled'] && $c['has_keys'] && $c['ipn_id'] !== '' && $c['ipn_url'] === $this->ipnUrl();
    }

    public function token(): string
    {
        $s = $this->raw();
        if (empty($s['hook_token'])) {
            $s['hook_token'] = Str::random(32);
            Setting::put(self::KEY, $s);
        }

        return (string) $s['hook_token'];
    }

    public function valid(string $token): bool
    {
        $s = $this->raw();

        return ! empty($s['hook_token']) && hash_equals((string) $s['hook_token'], $token);
    }

    public function ipnUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/hooks/pay/'.$this->token().'/card';
    }

    private function need(User $by): void
    {
        if (! $by->allows('finance.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    public function save(User $by, array $in): void
    {
        $this->need($by);
        $s = $this->raw();
        $s['environment'] = ($in['environment'] ?? 'sandbox') === 'live' ? 'live' : 'sandbox';
        $s['enabled'] = ! empty($in['enabled']);
        $changed = false;
        foreach (['consumer_key', 'consumer_secret'] as $k) {
            if (trim((string) ($in[$k] ?? '')) !== '') {
                $s[$k] = Crypt::encryptString(trim((string) $in[$k]));
                $changed = true;
            }
        }
        if ($s['enabled'] && (empty($s['consumer_key']) || empty($s['consumer_secret']))) {
            throw ValidationException::withMessages(['consumer_key' => 'Save the consumer key and secret before switching card payments on.']);
        }
        if (($s['environment'] !== ($this->raw()['environment'] ?? 'sandbox')) || $changed) {
            $s['ipn_id'] = null;   // the notification address was registered with other keys or another environment
            $s['ipn_url'] = null;
            Cache::forget($this->cacheKey());
        }
        $s['hook_token'] = $s['hook_token'] ?? Str::random(32);
        Setting::put(self::KEY, $s);
        Audit::record('pesapal.settings', 'pesapal', null, null, ['enabled' => $s['enabled'], 'environment' => $s['environment'], 'keys_changed' => $changed]);
    }

    private function base(?string $env = null): string
    {
        return ($env ?? $this->settings()['environment']) === 'live' ? 'https://pay.pesapal.com/v3' : 'https://cybqa.pesapal.com/pesapalv3';
    }

    private function cacheKey(): string
    {
        return 'pesapal.bearer.'.$this->settings()['environment'];
    }

    private function bearer(): string
    {
        $s = $this->raw();
        if (empty($s['consumer_key']) || empty($s['consumer_secret'])) {
            throw new ApiError('Card payments are not set up.', 'NOT_ENABLED', 409);
        }

        return Cache::remember($this->cacheKey(), 240, function () use ($s) {
            try {
                $r = Http::timeout(20)->acceptJson()->post($this->base().'/api/Auth/RequestToken', ['consumer_key' => Crypt::decryptString($s['consumer_key']), 'consumer_secret' => Crypt::decryptString($s['consumer_secret'])]);
            } catch (Throwable) {
                throw new ApiError('Could not reach Pesapal just now. Try again.', 'PESAPAL', 502);
            }
            if (! $r->successful() || ! $r->json('token')) {
                throw new ApiError('Pesapal rejected the consumer key and secret.', 'PESAPAL', 502);
            }

            return (string) $r->json('token');
        });
    }

    /** Tells Pesapal where to send payment notifications and keeps the id it gives back. @return array{ok: bool, message: string} */
    public function registerIpn(User $by): array
    {
        $this->need($by);
        $s = $this->raw();
        if (empty($s['consumer_key']) || empty($s['consumer_secret'])) {
            return ['ok' => false, 'message' => 'Save the consumer key and secret first.'];
        }
        $url = $this->ipnUrl();
        try {
            $r = Http::timeout(20)->acceptJson()->withToken($this->bearer())->post($this->base().'/api/URLSetup/RegisterIPN', ['url' => $url, 'ipn_notification_type' => 'GET']);
        } catch (ApiError $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'Could not reach Pesapal just now. Try again.'];
        }
        $id = (string) $r->json('ipn_id');
        $ok = $r->successful() && $id !== '';
        $s['ipn_id'] = $ok ? $id : null;
        $s['ipn_url'] = $ok ? $url : null;
        $s['registered_note'] = $ok ? 'Registered with Pesapal.' : (string) ($r->json('error.message') ?: 'Pesapal did not accept the address.');
        Setting::put(self::KEY, $s);
        Audit::record('pesapal.register_ipn', 'pesapal', null, null, ['ok' => $ok]);

        return ['ok' => $ok, 'message' => $s['registered_note']];
    }

    /**
     * Start a card payment. Returns Pesapal's tracking id and the page to send the buyer to.
     *
     * @param  array{reference: string, amount_cents: int, currency: string, description: string, callback_url: string, name: string, email: string, phone: ?string}  $o
     * @return array{tracking_id: string, redirect_url: string}
     */
    public function submit(array $o): array
    {
        if (! $this->ready()) {
            throw new ApiError('Card payment is not switched on.', 'NOT_ENABLED', 409);
        }
        [$first, $last] = array_pad(explode(' ', trim($o['name']), 2), 2, '');
        try {
            $r = Http::timeout(25)->acceptJson()->withToken($this->bearer())->post($this->base().'/api/Transactions/SubmitOrderRequest', [
                'id' => mb_substr($o['reference'], 0, 50), 'currency' => strtoupper($o['currency']), 'amount' => round($o['amount_cents'] / 100, 2), 'description' => mb_substr($o['description'], 0, 100),
                'callback_url' => $o['callback_url'], 'notification_id' => $this->settings()['ipn_id'],
                'billing_address' => ['email_address' => $o['email'], 'phone_number' => $o['phone'] ?: null, 'first_name' => $first, 'last_name' => $last],
            ]);
        } catch (ApiError $e) {
            throw $e;
        } catch (Throwable) {
            throw new ApiError('Could not reach Pesapal just now. Try again.', 'PESAPAL', 502);
        }
        $track = (string) $r->json('order_tracking_id');
        $url = (string) $r->json('redirect_url');
        if (! $r->successful() || $track === '' || $url === '') {
            throw new ApiError((string) ($r->json('error.message') ?: 'Pesapal did not start the payment.'), 'PESAPAL', 502);
        }

        return ['tracking_id' => $track, 'redirect_url' => $url];
    }

    /**
     * What Pesapal says about an order, read with our own keys. state: paid | failed | pending.
     *
     * @return array{state: string, amount_cents: int, currency: string, reference: string, merchant_reference: string, method: string}|null null when Pesapal cannot be reached
     */
    public function status(string $trackingId): ?array
    {
        try {
            $r = Http::timeout(20)->acceptJson()->withToken($this->bearer())->get($this->base().'/api/Transactions/GetTransactionStatus', ['orderTrackingId' => $trackingId]);
        } catch (Throwable) {
            return null;
        }
        if (! $r->successful() || $r->json('status_code') === null) {
            return null;
        }
        $code = (int) $r->json('status_code');   // 0 invalid (what an unpaid order reads as), 1 completed, 2 failed, 3 reversed

        return ['state' => $code === 1 ? 'paid' : (in_array($code, [2, 3], true) ? 'failed' : 'pending'),
            'amount_cents' => (int) round(((float) $r->json('amount')) * 100), 'currency' => strtoupper((string) $r->json('currency')), 'reference' => (string) ($r->json('confirmation_code') ?: $trackingId),
            'merchant_reference' => (string) $r->json('merchant_reference'), 'method' => (string) $r->json('payment_method')];
    }
}
