<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\Setting;
use App\Models\StaffCharge;
use App\Models\StaffChargeDeduction;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\StockItem;
use App\Models\StockReconciliation;
use App\Models\User;
use App\Models\VarianceDisposition;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The variance case of a stock count. What is missing is valued at cost. The tolerance rule says how much of it is allowed; the excess has to end in
 * a disposition: reclassify (it belongs to another account), write off, charge back to the people who had custody, or claim from a supplier or the insurer.
 * A count in a storage that has custodians or a tolerance rule cannot be approved while an excess has no disposition.
 *
 * A charge-back never reaches pay on its own: it is proposed, approved by someone with the right, acknowledged by the person, and released to payroll as a
 * staff charge only after the dispute window. Payroll still decides in which run to take it.
 */
class StockReconciliationService
{
    public const KINDS = ['reclassify' => 'Belongs to another account', 'writeoff' => 'Write off', 'chargeback' => 'Charge back to staff', 'supplier_claim' => 'Supplier claim', 'insurance_claim' => 'Insurance claim'];

    private function need(User $u, int $siteId, string $perm = 'stock.adjust'): void
    {
        if (! $u->allows($perm) || ! $u->canSeeSite($siteId)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    /** @return list<int> who has custody (open period) or, failing that, who is set as responsible for the storage */
    public function responsibles(StockCount $c): array
    {
        if (! $c->storage_id) {
            return [];
        }
        $p = app(CustodyService::class)->periodOfCount($c) ?? app(CustodyService::class)->current($c->storage_id);
        $ids = $p ? array_keys(app(CustodyService::class)->shares($p)) : [];

        return $ids ?: DB::table('storage_responsibles')->where('storage_id', $c->storage_id)->pluck('employee_id')->map(fn ($i) => (int) $i)->all();
    }

    /**
     * The count's result in money. A line counts only when something was counted.
     *
     * @return array{lines: list<array<string, mixed>>, shortage: int, surplus: int, expected: int}
     */
    public function assess(StockCount $c): array
    {
        $lines = [];
        $short = $over = $expected = 0;
        $items = StockItem::whereIn('id', StockCountLine::where('stock_count_id', $c->id)->pluck('stock_item_id'))->get()->keyBy('id');
        foreach (StockCountLine::where('stock_count_id', $c->id)->whereNotNull('counted_qty')->get() as $l) {
            $cost = $c->storage_id ? CostingService::unitCost($c->storage_id, $l->stock_item_id) : CostingService::siteUnitCost($c->site_id, $l->stock_item_id);
            $d = round((float) $l->counted_qty - (float) $l->expected_qty, 3);
            $value = (int) round(abs($d) * (float) ($cost ?? 0));
            $expected += (int) round((float) $l->expected_qty * (float) ($cost ?? 0));
            if ($d < 0) {
                $short += $value;
            } elseif ($d > 0) {
                $over += $value;
            }
            if ($d != 0.0) {
                $lines[] = ['item' => $items[$l->stock_item_id]->name ?? '?', 'unit' => $items[$l->stock_item_id]->unit ?? '', 'expected' => (float) $l->expected_qty, 'counted' => (float) $l->counted_qty, 'diff' => $d, 'unit_cost' => $cost, 'value' => $d < 0 ? -$value : $value, 'unvalued' => $cost === null];
            }
        }

        return ['lines' => $lines, 'shortage' => $short, 'surplus' => $over, 'expected' => $expected];
    }

    public function caseOf(StockCount $c): ?StockReconciliation
    {
        return StockReconciliation::where('stock_count_id', $c->id)->first();
    }

    /** The money figures for a count against its tolerance rule, without saving. @return array<string, mixed> */
    public function figures(StockCount $c): array
    {
        $a = $this->assess($c);
        $tol = app(ToleranceService::class);
        $date = \Illuminate\Support\Carbon::parse($c->approved_at ?? now())->toDateString();
        $rule = $c->storage_id ? $tol->ruleFor($c->site_id, $c->storage_id, $date) : null;
        $al = $rule ? $tol->allowance($rule, (int) $c->storage_id, $date, $c->id) : ['limit' => 0, 'used' => 0, 'room' => 0];
        $loss = $a['shortage'];
        $allowed = min($loss, $al['room']);
        $excess = $loss - $allowed;

        return $a + ['rule' => $rule, 'limit' => $al['limit'], 'used' => $al['used'], 'allowed' => $allowed, 'excess' => $excess, 'band' => $loss > 0 ? $tol->band($rule, $loss, $al['limit'], $excess) : 'green'];
    }

    /** Make (or refresh, while nothing has been decided) the case of a count. */
    public function open(StockCount $c): StockReconciliation
    {
        $f = $this->figures($c);
        $period = app(CustodyService::class)->periodOfCount($c);
        $data = ['storage_id' => $c->storage_id, 'period_id' => $period?->id, 'rule_id' => $f['rule']?->id, 'shortage_cents' => $f['shortage'], 'surplus_cents' => $f['surplus'], 'allowed_cents' => $f['allowed'], 'excess_cents' => $f['excess'], 'band' => $f['band']];
        $case = $this->caseOf($c);
        if (! $case) {
            return StockReconciliation::create($data + ['stock_count_id' => $c->id]);
        }
        if (! $case->dispositions()->where('status', '!=', 'cancelled')->exists() && ! $case->allowed_journal_id) {
            $case->update($data);
        }

        return $case;
    }

    /** What of the excess has no disposition yet. */
    public function remaining(StockReconciliation $case): int
    {
        return max(0, (int) $case->excess_cents - (int) $case->dispositions()->where('status', '!=', 'cancelled')->sum('amount_cents'));
    }

    /** Must something be decided before this count can be approved? */
    public function required(StockCount $c): bool
    {
        if (! $c->storage_id) {
            return false;
        }
        $f = $this->figures($c);
        if ($f['excess'] <= 0 || ($this->responsibles($c) === [] && ! $f['rule'])) {
            return false;
        }
        $case = $this->caseOf($c);

        return ! $case || (int) $case->excess_cents !== $f['excess'] ? true : $this->remaining($case) > 0;
    }

    private function money(mixed $v, string $field): int
    {
        return BookingService::cents($v, $field, false);
    }

    /**
     * Add a disposition for part (or all) of the excess.
     *
     * @param  array<string, mixed>  $in  amount (default: what is left), reason, account_id (reclassify), supplier_id, employee_ids[] and penalty (charge-back)
     * @return list<VarianceDisposition>
     */
    public function dispose(User $by, StockCount $c, string $kind, array $in): array
    {
        $this->need($by, $c->site_id);
        isset(self::KINDS[$kind]) || $this->fail('kind', 'Choose what happens to the shortage.');
        if (! in_array($c->status, ['submitted', 'approved'], true)) {
            throw new ApiError('Submit the count first.', 'BAD_STATE', 409);
        }

        return DB::transaction(function () use ($by, $c, $kind, $in) {
            $c = StockCount::lockForUpdate()->findOrFail($c->id);
            $case = $this->open($c);
            $left = $this->remaining($case);
            $left > 0 || throw new ApiError('There is no excess left to decide.', 'BAD_STATE', 409);
            $amount = ($in['amount'] ?? '') === '' ? $left : $this->money($in['amount'], 'amount');
            $amount <= $left || $this->fail('amount', 'No more than '.number_format($left / 100, 2).' is left to decide.');
            $reason = trim((string) ($in['reason'] ?? ''));
            mb_strlen($reason) >= 3 || $this->fail('reason', 'Write what you found.');
            $label = 'Stock shortage '.($c->number ?: '#'.$c->id);
            $out = [];
            if ($kind === 'chargeback') {
                $out = $this->proposeChargeback($by, $c, $case, $amount, $in, $reason);
            } else {
                $debit = match ($kind) {
                    'reclassify' => $this->expenseAccount($in['account_id'] ?? null)->id,
                    'writeoff' => ChartService::byKey('waste')->id,
                    'supplier_claim' => ChartService::byKey('supplier_claims')->id,
                    'insurance_claim' => ChartService::byKey('insurance_claims')->id,
                };
                $je = app(AccountingService::class)->post(now()->toDateString(), $label.': '.strtolower(self::KINDS[$kind]), [
                    ['account' => $debit, 'debit' => $amount, 'credit' => 0, 'site' => $c->site_id, 'memo' => $reason],
                    ['account' => ChartService::byKey('stock_variance')->id, 'debit' => 0, 'credit' => $amount, 'site' => $c->site_id],
                ], ['site_id' => $c->site_id, 'source_type' => 'stock_disposition', 'source_id' => $case->id, 'source_event' => $kind.'#'.(VarianceDisposition::where('stock_reconciliation_id', $case->id)->count() + 1), 'reason' => $reason, 'prepared_by' => $by->id]);
                $out[] = VarianceDisposition::create(['stock_reconciliation_id' => $case->id, 'kind' => $kind, 'amount_cents' => $amount, 'status' => 'posted', 'reason' => mb_substr($reason, 0, 250), 'gl_account_id' => $kind === 'reclassify' ? $debit : null,
                    'supplier_id' => $kind === 'supplier_claim' && ! empty($in['supplier_id']) ? (int) $in['supplier_id'] : null, 'journal_entry_id' => $je?->id, 'created_by' => $by->id]);
            }
            Audit::record('stockcase.dispose', 'stock_count', $c->id, null, ['kind' => $kind, 'amount_cents' => $amount], $reason, $c->site_id);

            return $out;
        });
    }

    private function expenseAccount(mixed $id): GlAccount
    {
        $a = GlAccount::where('id', (int) $id)->where('type', 'expense')->where('is_active', true)->first();

        return $a ?? $this->fail('account_id', 'Choose the expense account it belongs to.');
    }

    /** The people a charge-back falls on and each one's share, by custody hours (or equally). @return array<int, float> */
    public function culprits(StockCount $c, array $chosen = []): array
    {
        $chosen = collect($chosen)->map(fn ($i) => (int) $i)->filter()->unique()->values()->all();
        if ($chosen) {
            return array_fill_keys($chosen, 1 / count($chosen));
        }
        $p = app(CustodyService::class)->periodOfCount($c);
        $shares = $p ? app(CustodyService::class)->shares($p) : [];
        if ($shares) {
            return $shares;
        }
        $ids = $this->responsibles($c);

        return $ids ? array_fill_keys($ids, 1 / count($ids)) : [];
    }

    private function proposeChargeback(User $by, StockCount $c, StockReconciliation $case, int $amount, array $in, string $reason): array
    {
        $penalty = BookingService::cents($in['penalty'] ?? 0, 'penalty', true);
        $shares = $this->culprits($c, (array) ($in['employee_ids'] ?? []));
        $shares || $this->fail('employee_ids', 'Choose who answers for this shortage, or set who has custody of the storage.');
        Employee::whereIn('id', array_keys($shares))->count() === count($shares) || $this->fail('employee_ids', 'Choose employees from the list.');
        $rule = $case->rule_id ? \App\Models\ToleranceRule::find($case->rule_id) : null;
        $cap = (int) (Setting::get('chargeback_cap_cents') ?: 0);
        $out = [];
        $costLeft = $amount;
        $penLeft = $penalty;
        $n = count($shares);
        $i = 0;
        foreach ($shares as $emp => $share) {
            $i++;
            $cost = $i === $n ? $costLeft : (int) round($amount * $share);
            $pen = $i === $n ? $penLeft : (int) round($penalty * $share);
            $costLeft -= $cost;
            $penLeft -= $pen;
            if ($rule && ! app(ToleranceService::class)->acknowledged($rule, $emp)) {
                $this->fail('employee_ids', (Employee::find($emp)->display_name ?? 'An employee').' has not been told the tolerance rule ('.$rule->name.'). Record that they were before charging back.');
            }
            if ($cap > 0) {
                $month = VarianceDisposition::where('kind', 'chargeback')->where('employee_id', $emp)->where('status', '!=', 'cancelled')->where('created_at', '>=', now()->startOfMonth())->get()->sum(fn ($d) => $d->amount_cents + $d->penalty_cents);
                if ($month + $cost + $pen > $cap) {
                    $this->fail('employee_ids', (Employee::find($emp)->display_name ?? 'An employee').' would be charged more than the monthly limit of '.number_format($cap / 100, 2).'.');
                }
            }
            $out[] = VarianceDisposition::create(['stock_reconciliation_id' => $case->id, 'kind' => 'chargeback', 'amount_cents' => $cost, 'penalty_cents' => $pen, 'employee_id' => $emp, 'status' => 'proposed', 'reason' => mb_substr($reason, 0, 250), 'created_by' => $by->id]);
        }

        return $out;
    }

    private function chargeOf(VarianceDisposition $d): VarianceDisposition
    {
        $d->kind === 'chargeback' || throw new ApiError('That is not a charge-back.', 'BAD_STATE', 409);

        return $d;
    }

    /** Approve a proposed charge-back (or, after a dispute, confirm it again); the dispute window starts. */
    public function approve(User $by, VarianceDisposition $d): VarianceDisposition
    {
        return DB::transaction(function () use ($by, $d) {
            $d = $this->chargeOf(VarianceDisposition::lockForUpdate()->findOrFail($d->id));
            $site = $this->siteOf($d);
            $this->need($by, $site, 'stock.chargeback');
            in_array($d->status, ['proposed', 'disputed'], true) || throw new ApiError("A {$d->status} charge-back cannot be approved.", 'BAD_STATE', 409);
            if (Setting::needsSecond($by) && (int) $d->created_by === $by->id) {
                throw new ApiError('The person who proposed the charge-back cannot approve it.', 'SELF_APPROVAL', 403);
            }
            $days = (int) (Setting::get('chargeback_dispute_days') ?? 3);
            $d->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now(), 'dispute_until' => now()->addDays(max(0, $days))->toDateString(), 'dispute_note' => null]);
            Audit::record('chargeback.approve', 'variance_disposition', $d->id, null, ['until' => $d->dispute_until->toDateString()], null, $site);

            return $d;
        });
    }

    /** The person has been shown it and acknowledges (recorded by the user for them). */
    public function acknowledge(User $by, VarianceDisposition $d): VarianceDisposition
    {
        return DB::transaction(function () use ($by, $d) {
            $d = $this->chargeOf(VarianceDisposition::lockForUpdate()->findOrFail($d->id));
            $this->need($by, $this->siteOf($d), 'stock.chargeback');
            $d->status === 'approved' || throw new ApiError('Approve the charge-back first.', 'BAD_STATE', 409);
            $d->update(['status' => 'acknowledged', 'acknowledged_at' => now()]);
            Audit::record('chargeback.acknowledge', 'variance_disposition', $d->id, null, null, null, $this->siteOf($d));

            return $d;
        });
    }

    /** The person disputes it: it cannot be released until someone approves it again or cancels it. */
    public function dispute(User $by, VarianceDisposition $d, string $note): VarianceDisposition
    {
        mb_strlen(trim($note)) >= 3 || $this->fail('note', 'Write what is disputed.');

        return DB::transaction(function () use ($by, $d, $note) {
            $d = $this->chargeOf(VarianceDisposition::lockForUpdate()->findOrFail($d->id));
            $this->need($by, $this->siteOf($d), 'stock.chargeback');
            in_array($d->status, ['approved', 'acknowledged'], true) || throw new ApiError("A {$d->status} charge-back cannot be disputed.", 'BAD_STATE', 409);
            $d->update(['status' => 'disputed', 'dispute_note' => mb_substr(trim($note), 0, 250)]);
            Audit::record('chargeback.dispute', 'variance_disposition', $d->id, null, null, $note, $this->siteOf($d));

            return $d;
        });
    }

    /**
     * The person pays what the charge-back says, in cash, M-Pesa or bank, so payroll never sees it. Needs the charge-back approved and acknowledged;
     * paying is the person accepting it, so the dispute window does not have to run out first.
     */
    public function settle(User $by, VarianceDisposition $d, string $method, ?string $reference = null): VarianceDisposition
    {
        $acct = StaffChargeService::accountFor($method);

        return DB::transaction(function () use ($by, $d, $method, $reference, $acct) {
            $d = $this->chargeOf(VarianceDisposition::lockForUpdate()->findOrFail($d->id));
            $site = $this->siteOf($d);
            $this->need($by, $site, 'stock.chargeback');
            $d->status === 'acknowledged' || throw new ApiError('A charge-back can be paid once it is approved and the person has acknowledged it.', 'BAD_STATE', 409);
            $case = StockReconciliation::findOrFail($d->stock_reconciliation_id);
            $c = StockCount::findOrFail($case->stock_count_id);
            $total = $d->amount_cents + $d->penalty_cents;
            $label = 'Stock shortage '.($c->number ?: '#'.$c->id);
            $lines = [['account' => $acct, 'debit' => $total, 'credit' => 0, 'site' => $c->site_id, 'memo' => $reference ?: $d->reason],
                ['account' => ChartService::byKey('stock_variance')->id, 'debit' => 0, 'credit' => $d->amount_cents, 'site' => $c->site_id]];
            if ($d->penalty_cents > 0) {
                $lines[] = ['account' => ChartService::byKey('staff_penalties')->id, 'debit' => 0, 'credit' => $d->penalty_cents, 'site' => $c->site_id];
            }
            $je = app(AccountingService::class)->post(now()->toDateString(), $label.' paid by '.(Employee::find($d->employee_id)->display_name ?? 'staff').' ('.StaffChargeService::METHODS[$method].')', $lines,
                ['site_id' => $c->site_id, 'source_type' => 'stock_chargeback', 'source_id' => $d->id, 'source_event' => 'settled', 'reason' => $d->reason, 'prepared_by' => $by->id]);
            $d->update(['status' => 'settled', 'journal_entry_id' => $je?->id, 'paid_method' => $method, 'paid_reference' => $reference ? mb_substr(trim($reference), 0, 80) : null, 'paid_at' => now()]);
            Audit::record('chargeback.settle', 'variance_disposition', $d->id, null, ['method' => $method, 'amount_cents' => $total, 'reference' => $reference], null, $site);

            return $d;
        });
    }

    /** After the dispute window: books it against the staff and hands it to payroll as a staff charge. */
    public function release(User $by, VarianceDisposition $d): VarianceDisposition
    {
        return DB::transaction(function () use ($by, $d) {
            $d = $this->chargeOf(VarianceDisposition::lockForUpdate()->findOrFail($d->id));
            $site = $this->siteOf($d);
            $this->need($by, $site, 'stock.chargeback');
            $d->status === 'acknowledged' || throw new ApiError('A charge-back is released once it is approved and acknowledged.', 'BAD_STATE', 409);
            if ($d->dispute_until && now()->toDateString() < $d->dispute_until->toDateString()) {
                throw new ApiError('The dispute window runs until '.$d->dispute_until->format('j M Y').'.', 'DISPUTE_WINDOW', 409);
            }
            $case = StockReconciliation::findOrFail($d->stock_reconciliation_id);
            $c = StockCount::findOrFail($case->stock_count_id);
            $total = $d->amount_cents + $d->penalty_cents;
            $label = 'Stock shortage '.($c->number ?: '#'.$c->id).($c->storage_id ? ' ('.(\App\Models\Storage::find($c->storage_id)->name ?? '').')' : '');
            $lines = [['account' => ChartService::byKey('staff_receivable')->id, 'debit' => $total, 'credit' => 0, 'site' => $c->site_id, 'memo' => $d->reason],
                ['account' => ChartService::byKey('stock_variance')->id, 'debit' => 0, 'credit' => $d->amount_cents, 'site' => $c->site_id]];
            if ($d->penalty_cents > 0) {
                $lines[] = ['account' => ChartService::byKey('staff_penalties')->id, 'debit' => 0, 'credit' => $d->penalty_cents, 'site' => $c->site_id];
            }
            $je = app(AccountingService::class)->post(now()->toDateString(), $label.' charged to '.(Employee::find($d->employee_id)->display_name ?? 'staff'), $lines,
                ['site_id' => $c->site_id, 'source_type' => 'stock_chargeback', 'source_id' => $d->id, 'source_event' => 'released', 'reason' => $d->reason, 'prepared_by' => $by->id]);
            $ch = StaffCharge::create(['site_id' => $c->site_id, 'employee_id' => $d->employee_id, 'amount_cents' => $total, 'source' => 'stock_count', 'stock_reconciliation_id' => $case->id, 'disposition_id' => $d->id,
                'reason' => $label.($d->penalty_cents > 0 ? ' (cost and penalty)' : ''), 'created_by' => $by->id, 'journal_entry_id' => $je?->id]);
            $d->update(['status' => 'released', 'journal_entry_id' => $je?->id]);
            Audit::record('chargeback.release', 'variance_disposition', $d->id, null, ['staff_charge' => $ch->id, 'amount_cents' => $total], null, $site);

            return $d;
        });
    }

    /** Take a disposition back: its journal is reversed and a released charge cancelled, unless payroll has begun taking it. */
    public function cancel(User $by, VarianceDisposition $d, string $reason): VarianceDisposition
    {
        mb_strlen(trim($reason)) >= 3 || $this->fail('reason', 'Write why it is being cancelled.');

        return DB::transaction(function () use ($by, $d, $reason) {
            $d = VarianceDisposition::lockForUpdate()->findOrFail($d->id);
            $site = $this->siteOf($d);
            $this->need($by, $site);
            $d->status !== 'cancelled' || throw new ApiError('It is already cancelled.', 'BAD_STATE', 409);
            $ch = StaffCharge::where('disposition_id', $d->id)->first();
            if ($ch) {
                if ($ch->status !== 'open' || (int) $ch->recovered_cents > 0 || StaffChargeDeduction::where('staff_charge_id', $ch->id)->where('status', 'planned')->exists()) {
                    throw new ApiError('Payroll has begun taking this charge (or it was paid or waived), so it cannot be cancelled here. Undo that first.', 'BAD_STATE', 409);
                }
                $ch->update(['status' => 'voided', 'disposition_id' => null, 'stock_reconciliation_id' => null]);
            }
            if ($d->journal_entry_id) {
                app(ShiftPostingService::class)->reverse($by, JournalEntry::find($d->journal_entry_id), $reason);
            }
            $d->update(['status' => 'cancelled', 'dispute_note' => mb_substr(trim($reason), 0, 250)]);
            Audit::record('stockcase.cancel', 'variance_disposition', $d->id, ['kind' => $d->kind, 'amount_cents' => $d->amount_cents], null, $reason, $site);

            return $d;
        });
    }

    private function siteOf(VarianceDisposition $d): int
    {
        return (int) StockReconciliation::join('stock_counts', 'stock_counts.id', '=', 'stock_reconciliations.stock_count_id')->where('stock_reconciliations.id', $d->stock_reconciliation_id)->value('stock_counts.site_id');
    }

    /** The count was approved: the allowed part of the loss is booked as allowed loss, once. */
    public function onApproved(User $by, StockCount $c): void
    {
        if (! $c->storage_id) {
            return;
        }
        $case = $this->open($c);
        if ($case->allowed_cents > 0 && ! $case->allowed_journal_id) {
            $je = app(AccountingService::class)->post(now()->toDateString(), 'Allowed stock loss, count '.($c->number ?: '#'.$c->id), [
                ['account' => ChartService::byKey('stock_allowed_loss')->id, 'debit' => $case->allowed_cents, 'credit' => 0, 'site' => $c->site_id],
                ['account' => ChartService::byKey('stock_variance')->id, 'debit' => 0, 'credit' => $case->allowed_cents, 'site' => $c->site_id],
            ], ['site_id' => $c->site_id, 'source_type' => 'stock_allowed', 'source_id' => $case->id, 'source_event' => 'allowed', 'prepared_by' => $by->id]);
            $case->update(['allowed_journal_id' => $je?->id]);
        }
    }

    /** The count was rejected or cancelled: its case and dispositions no longer stand. */
    public function reset(User $by, StockCount $c, string $reason): void
    {
        $case = $this->caseOf($c);
        if (! $case) {
            return;
        }
        foreach ($case->dispositions()->where('status', '!=', 'cancelled')->get() as $d) {
            $this->cancel($by, $d, $reason);
        }
        if ($case->allowed_journal_id) {
            app(ShiftPostingService::class)->reverse($by, JournalEntry::find($case->allowed_journal_id), $reason);
        }
        $case->delete();
    }
}
