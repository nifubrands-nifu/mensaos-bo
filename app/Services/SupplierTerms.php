<?php

namespace App\Services;

use App\Models\Supplier;
use App\Models\SupplierProduct;
use Carbon\Carbon;

/** Payment due dates (delay, then the supplier's payment weekday) and price control against the agreed prices. */
class SupplierTerms
{
    public const CONTROLS = ['off' => 'No control', 'warn' => 'Warn when above or below the agreed price', 'block_above' => 'Refuse a price above the agreed price', 'block_any' => 'Refuse any price different from the agreed price'];

    public static function dueDate(Supplier $s, string $invoiceDate): string
    {
        $d = Carbon::parse($invoiceDate)->addDays((int) $s->payment_terms_days);
        if ($s->payment_weekday && $s->payment_weekday >= 1 && $s->payment_weekday <= 7) {
            while ($d->dayOfWeekIso !== (int) $s->payment_weekday) {
                $d->addDay();
            }
        }

        return $d->toDateString();
    }

    /** @return array{level: string, message: ?string} level: ok | warn | block */
    public static function priceCheck(Supplier $s, int $itemId, int $costCents): array
    {
        $ok = ['level' => 'ok', 'message' => null];
        if ($s->price_control === 'off' || ! isset(self::CONTROLS[$s->price_control])) {
            return $ok;
        }
        $listed = app(SupplierPriceService::class)->priceOn($s->id, $itemId);
        $agreed = $listed['price_cents'] ?? SupplierProduct::where('supplier_id', $s->id)->where('stock_item_id', $itemId)->where('is_active', true)->whereNotNull('price_cents')->orderBy('id')->value('price_cents');   // an approved price list wins over the price noted on the item
        if ($agreed === null || (int) $agreed === $costCents) {
            return $ok;
        }
        $msg = 'priced at '.number_format($costCents / 100, 2).' but '.number_format($agreed / 100, 2).' is agreed with '.$s->name.'.';
        $above = $costCents > (int) $agreed;
        if ($s->price_control === 'block_any' || ($s->price_control === 'block_above' && $above)) {
            return ['level' => 'block', 'message' => $msg];
        }

        return ['level' => 'warn', 'message' => $msg];
    }
}
