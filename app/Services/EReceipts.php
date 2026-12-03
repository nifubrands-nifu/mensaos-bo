<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Site;
use App\Services\Messaging\Messenger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * E-receipts by WhatsApp (or SMS). A guest gets one when the till asked for it (a number typed with the guest's agreement) or when a loyalty guest has agreed to service messages.
 * The message carries a link to the full receipt, which is a plain page that needs no sign-in but cannot be guessed. Sent at most once per order.
 * WhatsApp needs an approved template to start a conversation: set its name in Settings; without one the text only reaches guests who wrote to the business in the last 24 hours.
 */
class EReceipts
{
    public const DEFAULTS = ['enabled' => true, 'channel' => 'whatsapp', 'fallback_sms' => true, 'template' => '', 'show_items' => true];

    /** @return array<string, mixed> */
    public static function settings(): array
    {
        return array_merge(self::DEFAULTS, (array) (Setting::get('eceipt') ?: []));
    }

    public function link(Sale $sale): string
    {
        // Only a hash is kept, so the link exists only in the message it was made for.
        $token = Str::random(28);
        DB::table('eceipt_tokens')->insert(['sale_id' => $sale->id, 'token_hash' => hash('sha256', $token), 'created_at' => now()]);

        return url('/receipt/'.$token);
    }

    public function forClosedOrder(Sale $sale, Site $site, array $p): void
    {
        $s = self::settings();
        if (! $s['enabled'] || $sale->status !== 'closed') {
            return;
        }
        $to = null;
        $customer = $sale->customer_id ? Customer::find($sale->customer_id) : null;
        $channel = (string) $s['channel'];
        if (! empty($p['eceipt']['phone'])) {
            $to = (string) $p['eceipt']['phone'];       // typed at the till with the guest's agreement
            $channel = in_array($p['eceipt']['channel'] ?? '', ['whatsapp', 'sms'], true) ? $p['eceipt']['channel'] : $channel;
        } elseif ($customer) {
            $m = app(Messenger::class);
            foreach (array_unique([$channel, $channel === 'whatsapp' && $s['fallback_sms'] ? 'sms' : null]) as $ch) {
                if ($ch && app(CustomerService::class)->mayContact($customer->id, $ch, 'service') && ($addr = $m->address($customer, $ch))) {
                    [$channel, $to] = [$ch, $addr];
                    break;
                }
            }
        }
        if (! $to) {
            return;
        }
        if (DB::table('outbound_messages')->where('dedupe_key', 'eceipt:'.$site->id.':'.$sale->pos_order_id)->exists()) {
            return;
        }
        $link = $this->link($sale);
        $first = $customer ? (explode(' ', trim($customer->display_name))[0] ?? '') : '';
        $money = fn (int $c) => $site->currency.' '.number_format($c / 100, 2);
        $items = '';
        if ($s['show_items']) {
            foreach (array_slice((array) $sale->lines, 0, 12) as $l) {
                $items .= "\n".rtrim(rtrim(number_format((float) ($l['qty'] ?? 1), 2), '0'), '.').' x '.($l['name'] ?? 'Item').'  '.$money((int) ($l['total_cents'] ?? 0));
            }
        }
        $body = $site->name."\nReceipt #".$sale->pos_order_id.' · '.$sale->closed_at?->setTimezone($site->timezone ?: 'UTC')->format('d M Y H:i').$items."\nTotal ".$money((int) $sale->total_cents)."\nThank you! ".$link;
        $tpl = $channel === 'whatsapp' && $s['template'] !== '' ? (string) $s['template'] : null;
        app(Messenger::class)->queue($channel, 'eceipt', $to, $body, 'eceipt:'.$site->id.':'.$sale->pos_order_id, $customer?->id, $site->id, $tpl, $tpl ? [$first ?: 'there', $site->name, '#'.$sale->pos_order_id, $money((int) $sale->total_cents), $link] : []);
    }

    /** @return array{sale: Sale, site: Site}|null */
    public function find(string $token): ?array
    {
        $row = DB::table('eceipt_tokens')->where('token_hash', hash('sha256', $token))->first();
        $sale = $row ? Sale::find($row->sale_id) : null;

        return $sale ? ['sale' => $sale, 'site' => $sale->site] : null;
    }
}
