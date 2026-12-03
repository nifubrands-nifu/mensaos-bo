<?php

namespace App\Services;

use App\Models\ConsumptionPolicy;
use App\Models\GlAccount;
use App\Models\StockItem;
use App\Models\Storage;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What stock issued to a storage turns into. By default it stays inventory in that storage. A policy says that, for a storage (and optionally a stock group),
 * it is consumed on issue instead: it leaves stock and is expensed to the account named, with no stock held at the destination.
 */
class ConsumptionPolicyService
{
    public const TREATMENTS = ['inventory' => 'Stays in stock at the storage', 'expense' => 'Expensed when issued'];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    public function save(User $by, ?ConsumptionPolicy $p, array $in): ConsumptionPolicy
    {
        $st = Storage::findOrFail((int) ($p?->storage_id ?? $in['storage_id'] ?? 0));
        if (! $by->allows('stock.policy') || ! $by->canSeeSite($st->site_id)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $treatment = (string) ($in['treatment'] ?? '');
        isset(self::TREATMENTS[$treatment]) || $this->fail('treatment', 'Choose what happens when stock is issued.');
        $group = ($in['stock_group_id'] ?? '') === '' ? null : (int) $in['stock_group_id'];
        $acct = null;
        if ($treatment === 'expense') {
            $acct = GlAccount::where('id', (int) ($in['expense_account_id'] ?? 0))->where('type', 'expense')->where('is_active', true)->value('id');
            $acct || $this->fail('expense_account_id', 'Choose the expense account it is charged to.');
        }
        $dupe = ConsumptionPolicy::where('storage_id', $st->id)->where('stock_group_id', $group)->where('is_active', true)->when($p, fn ($q) => $q->where('id', '!=', $p->id))->exists();
        $dupe && $this->fail('stock_group_id', 'This storage already has a policy for that group.');
        $data = ['site_id' => $st->site_id, 'storage_id' => $st->id, 'stock_group_id' => $group, 'treatment' => $treatment, 'expense_account_id' => $acct, 'is_active' => true, 'created_by' => $by->id];

        return DB::transaction(function () use ($by, $p, $data) {
            $p ? $p->update($data) : $p = ConsumptionPolicy::create($data);
            Audit::record('consumption_policy.save', 'consumption_policy', $p->id, null, $data, null, $p->site_id);

            return $p;
        });
    }

    public function toggle(User $by, ConsumptionPolicy $p): ConsumptionPolicy
    {
        ($by->allows('stock.policy') && $by->canSeeSite($p->site_id)) || throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        $p->update(['is_active' => ! $p->is_active]);
        Audit::record('consumption_policy.toggle', 'consumption_policy', $p->id, null, ['is_active' => $p->is_active], null, $p->site_id);

        return $p;
    }

    /** The policy that decides an item issued to a storage: the one for its group, else the storage's general one. Null means it stays inventory. */
    public function expenseAccountFor(int $storageId, StockItem $item): ?int
    {
        $q = ConsumptionPolicy::where('storage_id', $storageId)->where('is_active', true);
        $p = (clone $q)->where('stock_group_id', $item->stock_group_id)->whereNotNull('stock_group_id')->first() ?? (clone $q)->whereNull('stock_group_id')->first();

        return $p && $p->treatment === 'expense' ? (int) $p->expense_account_id : null;
    }
}
