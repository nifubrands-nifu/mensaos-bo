<?php

namespace App\Services\Messaging;

use App\Models\Integration;
use App\Services\Ops\IntegrationDecline;
use App\Services\Ops\IntegrationTransportError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Africa's Talking SMS. Production: api.africastalking.com. Sandbox: api.sandbox.africastalking.com (the integration's environment picks it).
 * The credential is the account API key; the username is "sandbox" in the sandbox. A send is never repeated after an unclear failure.
 */
class AfricasTalkingSms
{
    private function host(Integration $i): string
    {
        return $i->environment === 'production' ? 'https://api.africastalking.com' : 'https://api.sandbox.africastalking.com';
    }

    private function username(Integration $i): string
    {
        return $i->environment === 'production' ? (string) ($i->settings['username'] ?? '') : 'sandbox';
    }

    /** @param array<string, string> $secrets @return array{ref?: string, message?: string} */
    public function send(Integration $i, array $payload, array $secrets): array
    {
        $key = (string) ($secrets['api_key'] ?? '');
        $to = Phone::e164((string) ($payload['to'] ?? ''), (string) ($i->settings['country_code'] ?? '254')) ?? throw new IntegrationDecline('That is not a valid phone number.', 'BAD_NUMBER');
        $form = ['username' => $this->username($i), 'to' => $to, 'message' => (string) ($payload['message'] ?? ''), 'bulkSMSMode' => 1];
        ($from = trim((string) ($payload['sender'] ?? $i->settings['sender'] ?? ''))) !== '' && $from !== '-' && $form['from'] = $from;
        try {
            $res = Http::timeout(max(1, (int) $i->timeout_seconds))->asForm()->withHeaders(['apiKey' => $key, 'Accept' => 'application/json'])->post($this->host($i).'/version1/messaging', $form);
        } catch (ConnectionException) {
            throw new IntegrationTransportError('Africa\'s Talking could not be reached.');
        }
        if ($res->serverError() || $res->status() === 429) {
            throw new IntegrationTransportError('Africa\'s Talking answered '.$res->status().'.');
        }
        if ($res->status() === 401) {
            throw new IntegrationDecline('Africa\'s Talking refused the API key or username.', 'AUTH');
        }
        $r = $res->json('SMSMessageData.Recipients.0');
        if (! $res->successful() || ! is_array($r)) {
            throw new IntegrationDecline(mb_substr((string) ($res->json('SMSMessageData.Message') ?: 'Africa\'s Talking did not accept the message.'), 0, 200), 'HTTP_'.$res->status());
        }
        if (! in_array((int) ($r['statusCode'] ?? 0), [100, 101, 102], true)) {
            throw new IntegrationDecline('Not sent: '.($r['status'] ?? 'refused').'.', 'AT_'.($r['statusCode'] ?? 'X'));
        }

        return ['ref' => (string) ($r['messageId'] ?? ''), 'message' => 'Accepted'.(isset($r['cost']) ? ' ('.$r['cost'].')' : '')];
    }

    /** The account balance as a number (the currency prefix is dropped), or null when it cannot be read. @param array<string, string> $secrets */
    public function balance(Integration $i, array $secrets): ?float
    {
        try {
            $res = Http::timeout(max(1, (int) $i->timeout_seconds))->withHeaders(['apiKey' => (string) ($secrets['api_key'] ?? ''), 'Accept' => 'application/json'])->get($this->host($i).'/version1/user', ['username' => $this->username($i)]);
        } catch (ConnectionException) {
            return null;
        }

        return $res->successful() && preg_match('/-?\d+(\.\d+)?/', (string) $res->json('UserData.balance'), $m) ? (float) $m[0] : null;
    }

    /** @param array<string, string> $secrets @return array{ok: bool, message: string} */
    public function ping(Integration $i, array $secrets): array
    {
        if (($secrets['api_key'] ?? '') === '') {
            return ['ok' => false, 'message' => 'Add the API key first.'];
        }
        try {
            $res = Http::timeout(max(1, (int) $i->timeout_seconds))->withHeaders(['apiKey' => $secrets['api_key'], 'Accept' => 'application/json'])->get($this->host($i).'/version1/user', ['username' => $this->username($i)]);
        } catch (ConnectionException) {
            return ['ok' => false, 'message' => 'Africa\'s Talking could not be reached.'];
        }
        if ($res->status() === 401) {
            return ['ok' => false, 'message' => 'Africa\'s Talking refused the API key or username.'];
        }

        return $res->successful() ? ['ok' => true, 'message' => 'Connected. Balance: '.($res->json('UserData.balance') ?? 'unknown').'.'] : ['ok' => false, 'message' => 'Africa\'s Talking answered '.$res->status().'.'];
    }
}
