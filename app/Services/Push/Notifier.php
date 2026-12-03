<?php

namespace App\Services\Push;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Tells a Back Office user something: always stored (the owner app shows it next time it asks) and pushed to their phones when they
 * allowed it. A push failing never affects the caller; a subscription the push service says is gone is removed.
 */
final class Notifier
{
    /** @return array{private_pem: string, public: string} the server's VAPID keys, made once */
    public static function vapid(): array
    {
        $v = Setting::get('vapid');
        if (! is_array($v) || empty($v['private_pem'])) {
            $v = WebPush::newKeyPair();
            Setting::put('vapid', $v);
        }

        return $v;
    }

    /**
     * Something needs a decision: tell everyone who holds the permission and may see the site, except the person who caused it.
     *
     * @param array<string, mixed> $data
     * @param null|callable(User): bool $may an extra check, e.g. may this user see that employee
     */
    public static function needsDecision(string $perm, ?int $siteId, ?int $exceptUserId, string $kind, string $title, ?string $body, array $data, ?callable $may = null): void
    {
        try {
            User::where('is_active', true)->get()->each(function (User $u) use ($perm, $siteId, $exceptUserId, $kind, $title, $body, $data, $may) {
                if ($u->id !== $exceptUserId && $u->allows($perm) && ($siteId === null || $u->canSeeSite($siteId)) && (! $may || $may($u))) {
                    self::toUser($u->id, $kind, $title, $body, $data);
                }
            });
        } catch (Throwable $e) {
            report($e);                                   // a failed alert must never undo the business action that caused it
        }
    }

    /** @param array<string, mixed> $data */
    public static function toUser(int $userId, string $kind, string $title, ?string $body = null, array $data = []): int
    {
        $id = DB::table('user_notifications')->insertGetId(['user_id' => $userId, 'kind' => $kind, 'title' => mb_substr($title, 0, 80), 'body' => $body === null ? null : mb_substr($body, 0, 200),
            'data' => $data ? json_encode($data) : null, 'created_at' => now(), 'updated_at' => now()]);
        try {
            self::push($userId, ['id' => $id, 'kind' => $kind, 'title' => $title, 'body' => $body, 'data' => $data]);
        } catch (Throwable $e) {
            report($e);
        }

        return $id;
    }

    /** @param array<string, mixed> $payload */
    private static function push(int $userId, array $payload): void
    {
        $subs = DB::table('user_push_subscriptions')->where('user_id', $userId)->get();
        if ($subs->isEmpty()) {
            return;
        }
        $v = self::vapid();
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        foreach ($subs as $s) {
            try {
                $body = WebPush::encrypt((string) $json, WebPush::unb64($s->p256dh), WebPush::unb64($s->auth));
                $res = Http::withHeaders([
                    'Authorization' => WebPush::vapidHeader($s->endpoint, $v['private_pem'], $v['public'], (string) config('backoffice.push.subject', 'mailto:support@example.com')),
                    'Content-Encoding' => 'aes128gcm', 'Content-Type' => 'application/octet-stream', 'TTL' => '3600', 'Urgency' => 'normal',
                ])->timeout(8)->withBody($body, 'application/octet-stream')->post($s->endpoint);
                if (in_array($res->status(), [404, 410], true)) {
                    DB::table('user_push_subscriptions')->where('id', $s->id)->delete();
                }
            } catch (Throwable) {
                // the push service is down: the notification is still waiting in the app
            }
        }
    }
}
