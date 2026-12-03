<?php

namespace App\Services;

use App\Models\Requisition;
use App\Models\Setting;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Requisitions: a site asks another site (a central kitchen or store) for stock. The requester drafts and submits; the supplying site approves
 * (it may give less than asked, with a reason), and fulfilling creates and sends a stock transfer, so the stock moves through the one transfer path
 * the receiving site already books. Every step is a stated transition with an actor and audit.
 */
class RequisitionService
{
    public const STATUSES = ['draft' => 'Draft', 'submitted' => 'Submitted', 'approved' => 'Approved', 'rejected' => 'Rejected', 'fulfilled' => 'Fulfilled', 'cancelled' => 'Cancelled'];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function bad(string $msg): never
    {
        throw new ApiError($msg, 'BAD_STATE', 409);
    }

    private function allow(User $u, string $perm, int $siteId): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if (! $u->canSeeSite($siteId)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
    }

    /** For screens: a requisition is visible to people who can see either of its sites. */
    public function visible(User $u, Requisition $r): void
    {
        abort_unless($u->canSeeSite($r->requesting_site_id) || $u->canSeeSite($r->supplying_site_id), 403, 'That site is not available to you.');
    }

    public function recent(User $u, ?string $status = null, int $limit = 200, ?\App\Support\DateRange $dr = null)
    {
        $ids = $u->siteIds();

        return Requisition::when($ids !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('requesting_site_id', $ids)->orWhereIn('supplying_site_id', $ids)))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($dr, fn ($q) => $dr->apply($q, 'created_at'))->orderByDesc('id')->limit($limit)->get();
    }

    private function cleanLines(array $lines): array
    {
        $out = [];
        $seen = [];
        foreach (array_values($lines) as $n => $l) {
            if (($l['stock_item_id'] ?? '') === '' && ($l['qty'] ?? '') === '') {
                continue;
            }
            $row = 'lines.'.$n;
            $item = StockItem::find((int) ($l['stock_item_id'] ?? 0));
            if (! $item || ! $item->is_active) {
                $this->fail($row, 'Line '.($n + 1).': choose an active stock item.');
            }
            if (isset($seen[$item->id])) {
                $this->fail($row, 'Line '.($n + 1).": {$item->name} is already on the requisition.");
            }
            $seen[$item->id] = true;
            if (! is_numeric($l['qty'] ?? null) || (float) $l['qty'] <= 0 || (float) $l['qty'] > 1000000) {
                $this->fail($row, 'Line '.($n + 1).': the quantity must be more than zero.');
            }
            $out[] = ['stock_item_id' => $item->id, 'qty_requested' => round((float) $l['qty'], 3)];
        }
        if (! $out) {
            $this->fail('lines', 'Add at least one line.');
        }

        return $out;
    }

    public function save(User $by, ?Requisition $r, int $requestingSiteId, int $supplyingSiteId, mixed $neededBy, ?string $notes, array $lines): Requisition
    {
        $this->allow($by, 'requisitions.manage', $requestingSiteId);
        if (! Site::where('id', $supplyingSiteId)->where('is_active', true)->exists()) {
            $this->fail('supplying_site_id', 'Choose the site that will supply the stock.');
        }
        if ($supplyingSiteId === $requestingSiteId) {
            $this->fail('supplying_site_id', 'The two sites must be different.');
        }
        $needed = trim((string) $neededBy) ?: null;
        if ($needed !== null && (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $needed) || $needed < now()->toDateString())) {
            $this->fail('needed_by', 'Use a date from today on, like 2026-12-31.');
        }
        $clean = $this->cleanLines($lines);

        return DB::transaction(function () use ($by, $r, $requestingSiteId, $supplyingSiteId, $needed, $notes, $clean) {
            $data = ['requesting_site_id' => $requestingSiteId, 'supplying_site_id' => $supplyingSiteId, 'needed_by' => $needed, 'notes' => $notes ? mb_substr(trim($notes), 0, 255) : null];
            if ($r) {
                $r = Requisition::lockForUpdate()->findOrFail($r->id);
                $this->allow($by, 'requisitions.manage', $r->requesting_site_id);
                $r->status === 'draft' || $this->bad('Only a draft can be edited.');
                $r->update($data);
                $r->lines()->delete();
            } else {
                $r = Requisition::create($data + ['status' => 'draft', 'created_by' => $by->id]);
                $r->update(['number' => 'REQ-'.str_pad((string) $r->id, 5, '0', STR_PAD_LEFT)]);
            }
            foreach ($clean as $l) {
                $r->lines()->create($l);
            }
            Audit::record('requisition.save', 'requisition', $r->id, null, ['number' => $r->number, 'lines' => count($clean), 'from' => $supplyingSiteId], null, $requestingSiteId);

            return $r;
        });
    }

    public function submit(User $by, Requisition $r): Requisition
    {
        return $this->step($by, $r, 'requisitions.manage', 'requesting', function (Requisition $r) {
            $r->status === 'draft' || $this->bad("A {$r->status} requisition cannot be submitted.");
            $r->lines()->exists() || $this->fail('lines', 'The requisition has no lines.');
            $r->update(['status' => 'submitted', 'submitted_at' => now()]);

            return [null, ['status' => 'submitted']];
        }, 'submit');
    }

    /**
     * The supplying site decides. $approved maps line id to the quantity granted (blank = all asked); giving less than asked needs a reason.
     *
     * @param array<int|string, mixed> $approved
     */
    public function approve(User $by, Requisition $r, array $approved = [], ?string $reason = null): Requisition
    {
        $reason = trim((string) $reason);

        return $this->step($by, $r, 'requisitions.approve', 'supplying', function (Requisition $r) use ($by, $approved, $reason) {
            $r->status === 'submitted' || $this->bad("A {$r->status} requisition cannot be approved.");
            if (Setting::needsSecond($by) && (int) $r->created_by === $by->id) {
                throw new ApiError('Another person must approve a requisition you made.', 'SELF_APPROVAL', 403);
            }
            $less = false;
            $any = false;
            foreach ($r->lines()->get() as $l) {
                $q = $approved[$l->id] ?? '';
                $q = $q === '' || $q === null ? $l->qty_requested : $q;
                if (! is_numeric($q) || (float) $q < 0 || (float) $q > $l->qty_requested + 0.0005) {
                    $this->fail('qty', 'Approved quantities are zero up to the quantity asked for.');
                }
                $q = round((float) $q, 3);
                $less = $less || $q < $l->qty_requested - 0.0005;
                $any = $any || $q > 0;
                $l->update(['qty_approved' => $q]);
            }
            $any || $this->fail('qty', 'Approve at least one line, or reject the requisition.');
            $less && $reason === '' && $this->fail('reason', 'Give a reason for approving less than was asked.');
            $r->update(['status' => 'approved', 'decided_by' => $by->id, 'decided_at' => now(), 'status_reason' => $reason ?: null]);

            return [$reason ?: null, ['status' => 'approved', 'less' => $less]];
        }, 'approve');
    }

    public function reject(User $by, Requisition $r, string $reason): Requisition
    {
        $reason = trim($reason);
        $reason === '' && $this->fail('reason', 'Give a reason.');

        return $this->step($by, $r, 'requisitions.approve', 'supplying', function (Requisition $r) use ($by, $reason) {
            $r->status === 'submitted' || $this->bad("A {$r->status} requisition cannot be rejected.");
            $r->update(['status' => 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'status_reason' => mb_substr($reason, 0, 255)]);

            return [$reason, ['status' => 'rejected']];
        }, 'reject');
    }

    /** The requester withdraws a draft or submitted requisition; the supplier may also call off an approved one that cannot be filled. */
    public function cancel(User $by, Requisition $r, string $reason): Requisition
    {
        $reason = trim($reason);
        $reason === '' && $this->fail('reason', 'Give a reason.');
        $fresh = Requisition::findOrFail($r->id);
        $side = $fresh->status === 'approved' ? 'supplying' : 'requesting';
        $perm = $side === 'supplying' ? 'requisitions.approve' : 'requisitions.manage';

        return $this->step($by, $r, $perm, $side, function (Requisition $r) use ($reason, $side) {
            $ok = $side === 'supplying' ? $r->status === 'approved' : in_array($r->status, ['draft', 'submitted'], true);
            $ok || $this->bad("A {$r->status} requisition cannot be cancelled by this side.");
            $r->update(['status' => 'cancelled', 'status_reason' => mb_substr($reason, 0, 255)]);

            return [$reason, ['status' => 'cancelled']];
        }, 'cancel');
    }

    /** Creates and sends the transfer for what was approved. If the stock is not there, nothing changes and the requisition stays approved. */
    public function fulfil(User $by, Requisition $r): Requisition
    {
        if (! $by->allows('stock.transfer')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }

        return $this->step($by, $r, 'requisitions.approve', 'supplying', function (Requisition $r) use ($by) {
            $r->status === 'approved' || $this->bad("A {$r->status} requisition cannot be fulfilled.");
            $lines = $r->lines()->where('qty_approved', '>', 0)->get()->map(fn ($l) => ['stock_item_id' => $l->stock_item_id, 'qty' => $l->qty_approved])->all();
            $svc = app(StockControlService::class);
            $t = $svc->saveTransfer($by, null, $r->supplying_site_id, $r->requesting_site_id, $lines, 'Requisition '.$r->number);
            $t = $svc->sendOrCancel($by, $t, 'send');
            $r->update(['status' => 'fulfilled', 'transfer_id' => $t->id]);

            return [null, ['status' => 'fulfilled', 'transfer' => $t->number]];
        }, 'fulfil');
    }

    private function step(User $by, Requisition $r, string $perm, string $side, callable $fn, string $action): Requisition
    {
        $site = $side === 'supplying' ? $r->supplying_site_id : $r->requesting_site_id;
        $this->allow($by, $perm, $site);

        return DB::transaction(function () use ($r, $fn, $action, $by) {
            $r = Requisition::lockForUpdate()->findOrFail($r->id);
            $before = ['status' => $r->status];
            [$reason, $after] = $fn($r);
            Audit::record('requisition.'.$action, 'requisition', $r->id, $before, $after, $reason, $r->status === 'draft' ? $r->requesting_site_id : $r->supplying_site_id, $by->id);

            return $r->refresh();
        });
    }

    public function transferOf(Requisition $r): ?StockTransfer
    {
        return $r->transfer_id ? StockTransfer::find($r->transfer_id) : null;
    }
}
