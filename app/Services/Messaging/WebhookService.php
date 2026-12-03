<?php

namespace App\Services\Messaging;

use App\Models\User;
use App\Services\Audit;
use App\Services\LoyaltyEvents;
use App\Services\Ops\HttpJsonDriver;
use App\Services\Ops\IntegrationDecline;
use App\Support\ApiError;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Outgoing webhooks: signed (HMAC-SHA256 over "timestamp.body"), retried with backoff, logged, and replayable by someone with the right. */
class WebhookService
{
    private const BACKOFF = [1, 5, 15, 60, 180, 720];

    /** @return array{id: int, secret: string} the secret is shown once */
    public function create(User $by, string $name, string $url, array $events): array
    {
        $by->allows('loyalty.manage') || throw new ApiError('You may not manage webhooks.', 'FORBIDDEN', 403);
        $this->checkUrl($url);
        $events = array_values(array_intersect($events, array_merge(['*'], array_keys(LoyaltyEvents::EVENTS)))) ?: ['*'];
        $secret = 'whsec_'.Str::random(32);
        $id = DB::table('webhook_subscriptions')->insertGetId(['name' => mb_substr(trim($name), 0, 80) ?: 'Webhook', 'url' => $url, 'secret' => Crypt::encryptString($secret), 'events' => json_encode($events), 'active' => true, 'created_by' => $by->id, 'created_at' => now(), 'updated_at' => now()]);
        Audit::record('webhook.create', 'webhook', $id, null, ['url' => $url, 'events' => $events], null, null, $by->id);

        return ['id' => $id, 'secret' => $secret];
    }

    public function toggle(User $by, int $id, bool $on): void
    {
        $by->allows('loyalty.manage') || throw new ApiError('You may not manage webhooks.', 'FORBIDDEN', 403);
        DB::table('webhook_subscriptions')->where('id', $id)->update(['active' => $on, 'updated_at' => now()]);
        Audit::record('webhook.toggle', 'webhook', $id, null, ['active' => $on], null, null, $by->id);
    }

    private function checkUrl(string $url): void
    {
        try {
            HttpJsonDriver::guardUrl($url);
        } catch (IntegrationDecline $e) {
            throw new ApiError($e->getMessage(), 'VALIDATION_FAILED', 422);
        }
    }

    public static function sign(string $secret, int $ts, string $body): string
    {
        return 't='.$ts.',v1='.hash_hmac('sha256', $ts.'.'.$body, $secret);
    }

    /** @return int deliveries tried */
    public function deliverDue(int $limit = 50): int
    {
        $n = 0;
        foreach (DB::table('webhook_deliveries')->where('status', 'queued')->where('next_attempt_at', '<=', now())->orderBy('id')->limit($limit)->get() as $d) {
            $this->deliver($d);
            $n++;
        }

        return $n;
    }

    public function deliver(object $d): void
    {
        $s = DB::table('webhook_subscriptions')->find($d->subscription_id);
        $attempts = $d->attempts + 1;
        if (! $s || ! $s->active) {
            DB::table('webhook_deliveries')->where('id', $d->id)->update(['status' => 'failed', 'attempts' => $attempts, 'last_error' => 'The subscription is off.', 'next_attempt_at' => null, 'updated_at' => now()]);

            return;
        }
        $code = null;
        $err = null;
        try {
            HttpJsonDriver::guardUrl($s->url);
            $body = (string) $d->payload;
            $ts = time();
            $res = Http::timeout(8)->withHeaders(['Content-Type' => 'application/json', 'X-MensaOS-Event' => $d->event, 'X-MensaOS-Delivery' => (string) $d->id, 'X-MensaOS-Signature' => self::sign(Crypt::decryptString($s->secret), $ts, $body)])
                ->withBody($body, 'application/json')->post($s->url);
            $code = $res->status();
            $res->successful() || $err = 'The receiver answered '.$code.'.';
        } catch (\Throwable $e) {
            $err = 'The receiver could not be reached.';
        }
        $more = $err && $attempts < count(self::BACKOFF) + 1;
        DB::table('webhook_deliveries')->where('id', $d->id)->update(['status' => $err ? ($more ? 'queued' : 'failed') : 'ok', 'attempts' => $attempts, 'response_code' => $code, 'last_error' => $err,
            'next_attempt_at' => $more ? now()->addMinutes(self::BACKOFF[$attempts - 1] ?? 720) : null, 'updated_at' => now()]);
    }

    public function replay(User $by, int $deliveryId): void
    {
        $by->allows('loyalty.manage') || throw new ApiError('You may not replay webhooks.', 'FORBIDDEN', 403);
        DB::table('webhook_deliveries')->where('id', $deliveryId)->update(['status' => 'queued', 'attempts' => 0, 'next_attempt_at' => now(), 'last_error' => null, 'updated_at' => now()]);
        Audit::record('webhook.replay', 'webhook_delivery', $deliveryId, null, null, null, null, $by->id);
    }
}
