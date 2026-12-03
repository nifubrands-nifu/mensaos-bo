<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Tells outside systems (webhook subscriptions) that something happened. Writing the delivery rows is all this does; sending happens later from the
 * scheduler, so a slow or broken subscriber can never delay a sale. A subscription never receives the same event twice.
 */
class LoyaltyEvents
{
    public const EVENTS = ['customer.registered' => 'Guest registered', 'wallet.credited' => 'Wallet credited', 'wallet.debited' => 'Wallet debited', 'points.earned' => 'Bonus points earned',
        'points.redeemed' => 'Points redeemed', 'order.paid' => 'Order paid (loyalty guest)', 'order.refunded' => 'Order voided or refunded (loyalty guest)', 'category.changed' => 'Guest category changed', 'campaign.activated' => 'Campaign switched on', 'campaign.message' => 'Campaign message to a guest'];

    /** @param array<string, mixed> $data */
    public function emit(string $event, array $data, string $dedupe): void
    {
        try {
            foreach (DB::table('webhook_subscriptions')->where('active', true)->get() as $s) {
                $ev = json_decode($s->events, true) ?: [];
                if (! in_array('*', $ev, true) && ! in_array($event, $ev, true)) {
                    continue;
                }
                $id = 'evt_'.substr(hash('sha256', $event.'|'.$dedupe), 0, 20);
                DB::table('webhook_deliveries')->insertOrIgnore(['subscription_id' => $s->id, 'event' => $event, 'dedupe_key' => mb_substr($event.'|'.$dedupe, 0, 120), 'payload' => json_encode(['id' => $id, 'event' => $event, 'created_at' => now()->toIso8601String(), 'data' => $data]),
                    'status' => 'queued', 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
        } catch (\Throwable $e) {
            report($e);   // an event that cannot be recorded must never fail the sale or the payment
        }
    }
}
