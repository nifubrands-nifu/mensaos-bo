<?php

namespace App\Services;

use App\Models\CustodyPeriod;
use App\Models\CustodyPeriodCustodian;
use App\Models\Employee;
use App\Models\Handover;
use App\Models\StockCount;
use App\Models\Storage;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who has a storage in their care. A custody period runs from one signed handover to the next. A handover is a count of the storage: it is counted,
 * the incoming custodian verifies and signs, the outgoing custodians' period closes and the incoming ones' opens. What a count finds missing belongs to
 * the custodians of the period it closes, in proportion to the hours each held it.
 */
class CustodyService
{
    private function need(User $u, int $siteId): void
    {
        if (! $u->allows('stock.handover') || ! $u->canSeeSite($siteId)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    public function current(int $storageId): ?CustodyPeriod
    {
        return CustodyPeriod::where('storage_id', $storageId)->whereNull('closed_at')->orderByDesc('id')->first();
    }

    /** @return list<int> the employees holding an open period right now */
    public function custodians(?CustodyPeriod $p): array
    {
        return $p ? CustodyPeriodCustodian::where('custody_period_id', $p->id)->whereNull('to_at')->pluck('employee_id')->map(fn ($i) => (int) $i)->all() : [];
    }

    /** @param list<int|string> $ids */
    private function employees(array $ids, string $field): array
    {
        $ids = collect($ids)->map(fn ($i) => (int) $i)->filter()->unique()->values()->all();
        $ids || $this->fail($field, 'Choose at least one employee.');
        Employee::whereIn('id', $ids)->count() === count($ids) || $this->fail($field, 'Choose employees from the list.');

        return $ids;
    }

    private function open(Storage $st, array $ids, Carbon $at): CustodyPeriod
    {
        $p = CustodyPeriod::create(['site_id' => $st->site_id, 'storage_id' => $st->id, 'opened_at' => $at]);
        foreach ($ids as $e) {
            CustodyPeriodCustodian::create(['custody_period_id' => $p->id, 'employee_id' => $e, 'from_at' => $at]);
        }

        return $p;
    }

    /** First custody of a storage (or a correction when nobody holds it): who holds it from now. */
    public function setInitial(User $by, Storage $st, array $employeeIds): CustodyPeriod
    {
        $this->need($by, $st->site_id);
        $ids = $this->employees($employeeIds, 'employee_ids');

        return DB::transaction(function () use ($by, $st, $ids) {
            if ($this->current($st->id)) {
                throw new ApiError('Someone already has custody of this storage. Change it with a handover.', 'BAD_STATE', 409);
            }
            $p = $this->open($st, $ids, now());
            Audit::record('custody.set', 'storage', $st->id, null, ['employees' => $ids], null, $st->site_id);

            return $p;
        });
    }

    /** Start a handover: the storage is counted and the incoming custodians will verify it. */
    public function start(User $by, Storage $st, array $incomingIds, ?string $note = null): Handover
    {
        $this->need($by, $st->site_id);
        $in = $this->employees($incomingIds, 'incoming_ids');

        return DB::transaction(function () use ($by, $st, $in, $note) {
            $p = $this->current($st->id);
            $out = $p ? $this->custodians($p) : DB::table('storage_responsibles')->where('storage_id', $st->id)->pluck('employee_id')->map(fn ($i) => (int) $i)->all();
            if (! $p) {
                $out || $this->fail('storage_id', 'Nobody has custody of this storage yet. Set who holds it first.');
                $p = $this->open($st, $out, now()->subSecond());
            }
            if (Handover::where('storage_id', $st->id)->where('status', 'counting')->exists()) {
                throw new ApiError('A handover for this storage is already being counted.', 'BAD_STATE', 409);
            }
            $count = app(StockControlService::class)->startCount($by, $st->site_id, 'Handover', $st->id);
            $h = Handover::create(['site_id' => $st->site_id, 'storage_id' => $st->id, 'outgoing_ids' => $out, 'incoming_ids' => $in, 'stock_count_id' => $count->id, 'status' => 'counting', 'note' => $note ? mb_substr(trim($note), 0, 255) : null, 'created_by' => $by->id]);
            $h->update(['number' => 'HND-'.str_pad((string) $h->id, 5, '0', STR_PAD_LEFT)]);
            Audit::record('handover.start', 'handover', $h->id, null, ['storage' => $st->code, 'outgoing' => $out, 'incoming' => $in, 'count' => $count->id], $note, $st->site_id);

            return $h;
        });
    }

    /** The incoming custodian has verified the count: custody moves. The count itself is approved separately. */
    public function sign(User $by, Handover $h): Handover
    {
        $this->need($by, $h->site_id);

        return DB::transaction(function () use ($by, $h) {
            $h = Handover::lockForUpdate()->findOrFail($h->id);
            $h->status === 'counting' || throw new ApiError("A {$h->status} handover cannot be signed.", 'BAD_STATE', 409);
            $count = StockCount::find($h->stock_count_id);
            ($count && in_array($count->status, ['submitted', 'approved'], true)) || $this->fail('count', 'The storage must be counted and the count submitted before the handover is signed.');
            $st = Storage::findOrFail($h->storage_id);
            $p = $this->current($st->id);
            if ($p) {
                $p->update(['closed_at' => now(), 'closed_by_handover_id' => $h->id]);
                CustodyPeriodCustodian::where('custody_period_id', $p->id)->whereNull('to_at')->update(['to_at' => now()]);
            }
            $this->open($st, (array) $h->incoming_ids, now());
            $h->update(['status' => 'signed', 'signed_by' => $by->id, 'signed_at' => now()]);
            Audit::record('handover.sign', 'handover', $h->id, ['status' => 'counting'], ['status' => 'signed'], null, $h->site_id);

            return $h;
        });
    }

    public function cancel(User $by, Handover $h, string $reason): Handover
    {
        $this->need($by, $h->site_id);
        mb_strlen(trim($reason)) >= 3 || $this->fail('reason', 'Write why the handover is cancelled.');

        return DB::transaction(function () use ($by, $h, $reason) {
            $h = Handover::lockForUpdate()->findOrFail($h->id);
            $h->status === 'counting' || throw new ApiError("A {$h->status} handover cannot be cancelled.", 'BAD_STATE', 409);
            $c = StockCount::find($h->stock_count_id);
            if ($c && in_array($c->status, ['open', 'submitted'], true)) {
                app(StockControlService::class)->countAction($by, $c, 'cancel', $reason);
            }
            $h->update(['status' => 'cancelled']);
            Audit::record('handover.cancel', 'handover', $h->id, null, ['status' => 'cancelled'], $reason, $h->site_id);

            return $h;
        });
    }

    /** The custody period a count belongs to: the one its handover closes (or will close). */
    public function periodOfCount(StockCount $c): ?CustodyPeriod
    {
        $h = Handover::where('stock_count_id', $c->id)->first();
        if (! $h) {
            return null;
        }

        return $h->status === 'signed' ? CustodyPeriod::where('closed_by_handover_id', $h->id)->first() : $this->current($c->storage_id);
    }

    /**
     * Each custodian's share of a period, by the hours they held it (equal when the hours are all zero).
     *
     * @return array<int, float> employee id => share, summing to 1
     */
    public function shares(CustodyPeriod $p): array
    {
        $end = $p->closed_at ?? now();
        $hours = [];
        foreach (CustodyPeriodCustodian::where('custody_period_id', $p->id)->get() as $c) {
            $a = max($c->from_at->timestamp, $p->opened_at->timestamp);
            $b = min(($c->to_at ?? $end)->timestamp, $end->timestamp);
            $hours[$c->employee_id] = ($hours[$c->employee_id] ?? 0) + max(0, $b - $a);
        }
        $sum = array_sum($hours);
        if ($sum <= 0) {
            return $hours ? array_map(fn () => 1 / count($hours), $hours) : [];
        }

        return array_map(fn ($h) => $h / $sum, $hours);
    }
}
