<?php

namespace App\Services;

use App\Models\StockLedger;
use App\Models\Storage;
use App\Models\User;
use App\Models\WriteOff;
use App\Services\Concerns\StockDocument;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * Write-off documents: several items out of one storage for one reason code (spoilage, expiry, breakage, theft, sample, other). Draft, then posted by a second
 * person when that is required; posted lines leave at the average cost and are valued. A void puts them back. They post as waste, so waste reports include them.
 */
class WriteOffService
{
    use StockDocument;

    public const REASONS = ['spoilage' => 'Spoilage', 'expiry' => 'Past its date', 'breakage' => 'Breakage', 'theft' => 'Theft or loss', 'sample' => 'Tasting or sample', 'other' => 'Other'];

    /** @param list<array{stock_item_id: mixed, qty: mixed}> $lines */
    public function save(User $by, ?WriteOff $w, int $siteId, mixed $storageId, string $reasonCode, ?string $note, array $lines): WriteOff
    {
        $this->allow($by, 'stock.adjust', $siteId);
        isset(self::REASONS[$reasonCode]) || $this->fail('reason_code', 'Choose a reason from the list.');
        if ($reasonCode === 'other' && trim((string) $note) === '') {
            $this->fail('note', 'Say what happened when the reason is "Other".');
        }
        $st = $this->storageOf($siteId, $storageId);
        $rows = $this->itemRows($lines);

        return DB::transaction(function () use ($by, $w, $siteId, $st, $reasonCode, $note, $rows) {
            $data = ['site_id' => $siteId, 'storage_id' => $st->id, 'reason_code' => $reasonCode, 'note' => $note ? mb_substr(trim($note), 0, 255) : null];
            if ($w) {
                $w = WriteOff::lockForUpdate()->findOrFail($w->id);
                $this->allow($by, 'stock.adjust', $w->site_id);
                $w->status === 'draft' || throw new ApiError('Only a draft can be edited.', 'BAD_STATE', 409);
                $w->update($data);
                $w->lines()->delete();
            } else {
                $w = WriteOff::create($data + ['number' => DocumentNumbers::next('WOF', $siteId), 'status' => 'draft', 'created_by' => $by->id]);
            }
            foreach ($rows as $x) {
                $w->lines()->create(['stock_item_id' => $x['item']->id, 'qty' => $x['qty']]);
            }
            Audit::record($w->wasRecentlyCreated ? 'writeoff.create' : 'writeoff.update', 'write_off', $w->id, null, ['number' => $w->number, 'lines' => count($rows), 'reason' => $reasonCode], null, $siteId);

            return $w->load('lines');
        });
    }

    /** post | cancel | void */
    public function act(User $by, WriteOff $w, string $action, ?string $reason = null): WriteOff
    {
        in_array($action, ['post', 'cancel', 'void'], true) || throw new ApiError('Unknown action.', 'BAD_ACTION', 422);
        $this->allow($by, 'stock.adjust', $w->site_id);
        $action === 'post' || $reason = $this->needReason($reason);

        return DB::transaction(function () use ($by, $w, $action, $reason) {
            $w = WriteOff::lockForUpdate()->findOrFail($w->id);
            $from = ['post' => 'draft', 'cancel' => 'draft', 'void' => 'posted'][$action];
            if ($w->status !== $from) {
                throw new ApiError("A {$w->status} write-off cannot be {$action}ed.", 'BAD_STATE', 409);
            }
            $st = Storage::findOrFail($w->storage_id);
            if ($action === 'post') {
                $this->secondPerson($by, $w->created_by, 'write-off');
                $this->checkOut($by, $st, $w->lines->mapWithKeys(fn ($l) => [$l->stock_item_id => $l->qty])->all());
                $value = 0.0;
                foreach ($w->lines as $l) {
                    $row = StockLedger::create(['site_id' => $w->site_id, 'storage_id' => $st->id, 'stock_item_id' => $l->stock_item_id, 'qty' => -$l->qty, 'type' => 'waste', 'ref_type' => 'write_off', 'ref_id' => $w->id,
                        'reason' => mb_substr(WriteOffService::REASONS[$w->reason_code].($w->note ? ': '.$w->note : ''), 0, 255), 'user_id' => $by->id]);
                    $l->update(['cost_unit_cents' => $row->unit_cost_cents]);
                    $value += ($row->unit_cost_cents ?? 0) * $l->qty;
                }
                $w->update(['status' => 'posted', 'value_cents' => (int) round($value), 'posted_by' => $by->id, 'posted_at' => now()]);
            } elseif ($action === 'void') {
                foreach ($w->lines as $l) {
                    StockLedger::create(['site_id' => $w->site_id, 'storage_id' => $st->id, 'stock_item_id' => $l->stock_item_id, 'qty' => $l->qty, 'unit_cost_cents' => $l->cost_unit_cents === null ? null : (int) round($l->cost_unit_cents),
                        'type' => 'write_off_void', 'ref_type' => 'write_off', 'ref_id' => $w->id, 'reason' => $reason, 'user_id' => $by->id]);
                }
                $w->update(['status' => 'voided', 'status_reason' => $reason]);
            } else {
                $w->update(['status' => 'cancelled', 'status_reason' => $reason]);
            }
            Audit::record("writeoff.$action", 'write_off', $w->id, ['status' => $from], ['status' => $w->status, 'value_cents' => $w->value_cents], $reason, $w->site_id);

            return $w;
        });
    }
}
