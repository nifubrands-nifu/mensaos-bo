<?php

namespace App\Services\Concerns;

use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\Storage;
use App\Models\User;
use App\Services\CostingService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;

/** Checks shared by the documents that move stock: who may, which site, which storage, and never below zero unless that is allowed. */
trait StockDocument
{
    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function allow(User $u, string $perm, ?int $siteId = null): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if ($siteId !== null && ! $u->canSeeSite($siteId)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
    }

    private function storageOf(int $siteId, mixed $id, string $field = 'storage_id'): Storage
    {
        if ($id === null || $id === '') {
            return CostingService::defaultStorage($siteId);
        }

        return Storage::where('id', (int) $id)->where('site_id', $siteId)->where('is_active', true)->first() ?? $this->fail($field, 'Choose one of this site\'s active storages.');
    }

    private function mayGoNegative(User $u): bool
    {
        return Setting::get('negative_stock') === 'allow' && $u->allows('stock.negative');
    }

    /** Lock the balances and refuse when something would go below zero. @param array<int, float> $out item id => quantity leaving */
    private function checkOut(User $u, Storage $st, array $out): void
    {
        if (! $out) {
            return;
        }
        $bal = StockBalance::where('storage_id', $st->id)->whereIn('stock_item_id', array_keys($out))->lockForUpdate()->get()->keyBy('stock_item_id');
        foreach ($out as $id => $q) {
            $have = (float) ($bal[$id]->qty ?? 0);
            if ($have - $q < -0.0005 && ! $this->mayGoNegative($u)) {
                $i = StockItem::find($id);
                throw new ApiError("Only {$have} {$i->unit} of {$i->name} in {$st->name}; that needs {$q}.", 'BELOW_ZERO', 422);
            }
        }
    }

    private function qtyOf(mixed $v, string $field = 'qty'): float
    {
        if (! is_numeric($v) || (float) $v <= 0 || (float) $v > 1000000) {
            $this->fail($field, 'Enter a quantity (more than zero).');
        }

        return round((float) $v, 3);
    }

    private function needReason(?string $r): string
    {
        $r = trim((string) $r);
        $r === '' && $this->fail('reason', 'Give a reason.');

        return mb_substr($r, 0, 255);
    }

    private function secondPerson(User $by, ?int $creatorId, string $what): void
    {
        if (Setting::needsSecond($by) && $creatorId !== null && $creatorId === $by->id) {
            throw new ApiError("The person who made the $what cannot post it.", 'SELF_APPROVAL', 403);
        }
    }

    /**
     * Clean a list of ['stock_item_id', 'qty', ...] rows: skips empty rows, one row per item, quantities above zero.
     *
     * @return list<array{item: StockItem, qty: float, row: array}>
     */
    private function itemRows(array $rows, string $field = 'lines'): array
    {
        $out = [];
        $seen = [];
        foreach ($rows as $n => $l) {
            if (($l['stock_item_id'] ?? '') === '' && ($l['qty'] ?? '') === '') {
                continue;
            }
            $i = StockItem::find((int) ($l['stock_item_id'] ?? 0));
            if (! $i || ! $i->is_active || $i->item_type === 'service') {
                $this->fail($field, 'Line '.($n + 1).': choose an active stocked item.');
            }
            isset($seen[$i->id]) && $this->fail($field, 'Line '.($n + 1).": {$i->name} is listed twice.");
            $seen[$i->id] = true;
            $out[] = ['item' => $i, 'qty' => $this->qtyOf($l['qty'] ?? null, $field), 'row' => $l];
        }
        $out || $this->fail($field, 'Add at least one line.');

        return $out;
    }
}
