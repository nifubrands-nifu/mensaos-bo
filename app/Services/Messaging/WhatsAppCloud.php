<?php

namespace App\Services\Messaging;

use App\Models\Integration;
use App\Services\Ops\IntegrationDecline;
use App\Services\Ops\IntegrationTransportError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp Business Cloud API. A message that starts a conversation must be an approved template; plain text only reaches a guest who wrote to the business in the last 24 hours.
 * Receipts and campaign messages should therefore use a template (settings: language; the template name travels with each message).
 */
class WhatsAppCloud
{
    private const BASE = 'https://graph.facebook.com/v20.0';

    /** @param array<string, string> $secrets @return array{ref?: string, message?: string} */
    public function send(Integration $i, array $payload, array $secrets): array
    {
        $id = trim((string) ($i->settings['phone_number_id'] ?? ''));
        $token = (string) ($secrets['access_token'] ?? $secrets['api_key'] ?? '');
        $id !== '' && $token !== '' || throw new IntegrationDecline('Set the phone number id and the access token first.', 'NOT_CONFIGURED');
        $to = Phone::e164((string) ($payload['to'] ?? ''), (string) ($i->settings['country_code'] ?? '254')) ?? throw new IntegrationDecline('That is not a valid phone number.', 'BAD_NUMBER');
        $body = ['messaging_product' => 'whatsapp', 'to' => ltrim($to, '+')];
        if (! empty($payload['template'])) {
            $params = array_map(fn ($p) => ['type' => 'text', 'text' => mb_substr((string) $p, 0, 200)], array_values((array) ($payload['params'] ?? [])));
            $body += ['type' => 'template', 'template' => ['name' => (string) $payload['template'], 'language' => ['code' => (string) ($i->settings['language'] ?? 'en')]] + ($params ? ['components' => [['type' => 'body', 'parameters' => $params]]] : [])];
        } elseif (! empty($payload['document_url'])) {
            $body += ['type' => 'document', 'document' => ['link' => (string) $payload['document_url'], 'filename' => mb_substr((string) ($payload['filename'] ?? 'Tickets.pdf'), 0, 100), 'caption' => mb_substr((string) ($payload['message'] ?? ''), 0, 1000)]];
        } else {
            $body += ['type' => 'text', 'text' => ['body' => mb_substr((string) ($payload['message'] ?? ''), 0, 1000), 'preview_url' => true]];
        }
        try {
            $res = Http::timeout(max(1, (int) $i->timeout_seconds))->withToken($token)->acceptJson()->post(self::BASE.'/'.rawurlencode($id).'/messages', $body);
        } catch (ConnectionException) {
            throw new IntegrationTransportError('WhatsApp could not be reached.');
        }
        if ($res->serverError() || $res->status() === 429) {
            throw new IntegrationTransportError('WhatsApp answered '.$res->status().'.');
        }
        if (! $res->successful()) {
            throw new IntegrationDecline(mb_substr((string) ($res->json('error.message') ?: 'WhatsApp refused the message ('.$res->status().').'), 0, 200), 'WA_'.($res->json('error.code') ?? $res->status()));
        }

        return ['ref' => (string) ($res->json('messages.0.id') ?? ''), 'message' => 'Accepted'];
    }

    /** @param array<string, string> $secrets @return array{ok: bool, message: string} */
    public function ping(Integration $i, array $secrets): array
    {
        $id = trim((string) ($i->settings['phone_number_id'] ?? ''));
        $token = (string) ($secrets['access_token'] ?? $secrets['api_key'] ?? '');
        if ($id === '' || $token === '') {
            return ['ok' => false, 'message' => 'Set the phone number id and the access token first.'];
        }
        try {
            $res = Http::timeout(max(1, (int) $i->timeout_seconds))->withToken($token)->acceptJson()->get(self::BASE.'/'.rawurlencode($id), ['fields' => 'display_phone_number,verified_name']);
        } catch (ConnectionException) {
            return ['ok' => false, 'message' => 'WhatsApp could not be reached.'];
        }

        return $res->successful() ? ['ok' => true, 'message' => 'Connected as '.($res->json('verified_name') ?: 'the business').' ('.($res->json('display_phone_number') ?: $id).').']
            : ['ok' => false, 'message' => mb_substr((string) ($res->json('error.message') ?: 'WhatsApp answered '.$res->status().'.'), 0, 160)];
    }
}
