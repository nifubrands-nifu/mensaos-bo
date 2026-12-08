<?php

namespace App\Services\Messaging;

use App\Models\Customer;
use App\Models\Integration;
use App\Models\Site;
use App\Services\CustomerService;
use App\Services\Ops\IntegrationService;
use App\Services\Ops\Redactor;
use App\Services\Push\WebPush;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Guest messages by SMS, WhatsApp and push. Messages are written to a queue first and sent by the scheduler, never inside a sale or a guest's request.
 * A message has a unique key, so a retry never sends twice; one whose outcome is unknown (the provider may have sent it) is left for a person.
 * Service messages (a receipt, a top-up confirmation) need the guest's service consent; offers need marketing consent. No answer means no.
 */
class Messenger
{
    public const CHANNELS = ['sms' => 'SMS', 'whatsapp' => 'WhatsApp', 'push' => 'App notification'];

    public const SERVICE_KINDS = ['eceipt', 'topup', 'balance', 'hold', 'otp'];

    private const BACKOFF = [1, 5, 15, 60, 180];

    private const ADAPTERS = ['sms' => ['sms_africastalking', 'sms'], 'whatsapp' => ['whatsapp_cloud', 'whatsapp']];

    /** Safe merge fields only: {name} becomes the value, anything unknown is removed. @param array<string, scalar|null> $vars */
    public static function render(string $tpl, array $vars): string
    {
        return trim(preg_replace('/\s{2,}/', ' ', preg_replace_callback('/\{(\w+)\}/', fn ($m) => (string) ($vars[$m[1]] ?? ''), $tpl) ?? '') ?? '');
    }

    public function address(Customer $c, string $channel): ?string
    {
        $kind = $channel === 'whatsapp' ? ['whatsapp', 'phone'] : ['phone', 'whatsapp'];
        foreach ($kind as $k) {
            $v = DB::table('customer_contacts')->where('customer_id', $c->id)->where('kind', $k)->where('is_active', true)->orderByDesc('is_primary')->value('value');
            if ($v) {
                return (string) $v;
            }
        }

        return null;
    }

    /** @return string queued | duplicate | suppressed | no_consent | no_address */
    public function queueToCustomer(string $channel, string $kind, Customer $c, string $body, string $dedupe, ?Site $site = null, ?string $template = null, array $params = []): string
    {
        $purpose = in_array($kind, self::SERVICE_KINDS, true) ? 'service' : 'marketing';
        $consentChannel = $channel === 'push' ? 'push' : $channel;
        if ($channel !== 'push' && ! app(CustomerService::class)->mayContact($c->id, $consentChannel, $purpose)) {
            return 'no_consent';
        }
        $to = $channel === 'push' ? 'app' : $this->address($c, $channel);
        if (! $to) {
            return 'no_address';
        }

        return $this->queue($channel, $kind, $to, $body, $dedupe, $c->id, $site?->id, $template, $params);
    }

    /** For a number given at the till (an e-receipt the guest asked for): the person at the counter confirmed it. */
    public function queue(string $channel, string $kind, string $to, string $body, string $dedupe, ?int $customerId = null, ?int $siteId = null, ?string $template = null, array $params = [], ?string $subject = null): string
    {
        $normal = $channel === 'push' ? $to : (Phone::e164($to) ?? $to);
        if ($channel !== 'push' && DB::table('message_suppressions')->where('channel', $channel)->where('address', $normal)->exists()) {
            return 'suppressed';
        }
        $n = DB::table('outbound_messages')->insertOrIgnore(['channel' => $channel, 'customer_id' => $customerId, 'site_id' => $siteId, 'kind' => $kind, 'to' => mb_substr($normal, 0, 80), 'subject' => $subject, 'body' => mb_substr($body, 0, 1500),
            'params' => $params ? json_encode($params) : null, 'template' => $template, 'dedupe_key' => mb_substr($dedupe, 0, 120), 'status' => 'queued', 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $n ? 'queued' : 'duplicate';
    }

    /** Sends what is due. @return int messages handled */
    public function dispatchDue(int $limit = 50): int
    {
        $n = 0;
        foreach (DB::table('outbound_messages')->where('status', 'queued')->where('next_attempt_at', '<=', now())->orderBy('id')->limit($limit)->get() as $m) {
            $this->sendOne($m);
            $n++;
        }

        return $n;
    }

    private function fail(object $m, string $err, bool $retry): void
    {
        $attempts = $m->attempts + 1;
        $more = $retry && $attempts < count(self::BACKOFF) + 1;
        DB::table('outbound_messages')->where('id', $m->id)->update(['attempts' => $attempts, 'status' => $more ? 'queued' : 'failed', 'next_attempt_at' => $more ? now()->addMinutes(self::BACKOFF[$attempts - 1] ?? 180) : null,
            'last_error' => mb_substr(Redactor::text($err), 0, 255), 'updated_at' => now()]);
    }

    public function sendOne(object $m): void
    {
        try {
            if ($m->channel === 'push') {
                $this->push($m);

                return;
            }
            $i = null;
            foreach (self::ADAPTERS[$m->channel] ?? [] as $adapter) {
                $i = Integration::where('adapter', $adapter)->where('status', 'enabled')->orderBy('id')->first();
                if ($i) {
                    break;
                }
            }
            if (! $i) {
                $this->fail($m, 'No '.(self::CHANNELS[$m->channel] ?? $m->channel).' service is switched on (Integrations).', true);

                return;
            }
            $ev = app(IntegrationService::class)->callSystem($i, 'send', ['channel' => $m->channel, 'to' => $m->to, 'message' => $m->body, 'sender' => (string) ($i->settings['sender'] ?? ''), 'reference' => $m->dedupe_key,
                'template' => $m->template ?: null, 'params' => $m->params && ! $m->template ? null : ($m->params ? json_decode($m->params, true) : null),
                'document_url' => $m->template ? null : (json_decode((string) $m->params, true)['document_url'] ?? null), 'filename' => $m->template ? null : (json_decode((string) $m->params, true)['filename'] ?? null)], 'om-'.$m->id.'-'.substr(md5($m->dedupe_key), 0, 12));
            match ($ev->status) {
                'ok' => DB::table('outbound_messages')->where('id', $m->id)->update(['status' => 'sent', 'sent_at' => now(), 'attempts' => $m->attempts + 1, 'provider_ref' => $ev->external_ref, 'last_error' => null, 'updated_at' => now()]),
                'unknown' => DB::table('outbound_messages')->where('id', $m->id)->update(['status' => 'unknown', 'attempts' => $m->attempts + 1, 'last_error' => 'The service may or may not have sent it. Check with the provider before sending again.', 'updated_at' => now()]),
                default => $this->fail($m, (string) ($ev->message ?: 'The service refused the message.'), (bool) $ev->retryable),
            };
        } catch (\Throwable $e) {
            report($e);
            $this->fail($m, $e->getMessage(), true);
        }
    }

    /** App notification to the guest's phones (web push). Gone subscriptions are removed. */
    private function push(object $m): void
    {
        $subs = DB::table('member_push_subscriptions')->where('customer_id', $m->customer_id)->get();
        if ($subs->isEmpty()) {
            DB::table('outbound_messages')->where('id', $m->id)->update(['status' => 'failed', 'attempts' => $m->attempts + 1, 'last_error' => 'The guest has not allowed notifications on any phone.', 'updated_at' => now()]);

            return;
        }
        $v = \App\Services\Push\Notifier::vapid();
        $json = json_encode(['kind' => $m->kind, 'title' => $m->subject ?: 'Loyalty', 'body' => $m->body], JSON_UNESCAPED_UNICODE);
        $sent = 0;
        foreach ($subs as $s) {
            try {
                $sub = json_decode(Crypt::decryptString($s->subscription), true);
                $body = WebPush::encrypt((string) $json, WebPush::unb64($sub['keys']['p256dh']), WebPush::unb64($sub['keys']['auth']));
                $res = Http::withHeaders(['Authorization' => WebPush::vapidHeader($sub['endpoint'], $v['private_pem'], $v['public'], (string) config('backoffice.push.subject', 'mailto:support@example.com')),
                    'Content-Encoding' => 'aes128gcm', 'TTL' => '3600'])->timeout(8)->withBody($body, 'application/octet-stream')->post($sub['endpoint']);
                if (in_array($res->status(), [404, 410], true)) {
                    DB::table('member_push_subscriptions')->where('id', $s->id)->delete();
                } elseif ($res->successful()) {
                    $sent++;
                }
            } catch (\Throwable) {
                // that phone is unreachable; the others may not be
            }
        }
        DB::table('outbound_messages')->where('id', $m->id)->update($sent ? ['status' => 'sent', 'sent_at' => now(), 'attempts' => $m->attempts + 1, 'last_error' => null, 'updated_at' => now()]
            : ['status' => 'failed', 'attempts' => $m->attempts + 1, 'last_error' => 'No phone accepted the notification.', 'updated_at' => now()]);
    }

    /** Resends a failed or unknown message once a person has decided to. */
    public function requeue(int $id): void
    {
        DB::table('outbound_messages')->where('id', $id)->whereIn('status', ['failed', 'unknown'])->update(['status' => 'queued', 'attempts' => 0, 'next_attempt_at' => now(), 'last_error' => null, 'updated_at' => now()]);
    }
}
