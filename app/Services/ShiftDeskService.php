<?php

namespace App\Services;

use App\Models\HouseEntry;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SalePayment;
use App\Models\Shift;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The Till Shift Manager: every till shift the POS reported, what happened in it, and the manager's acceptance of it.
 *
 * Colours: ongoing = blue; closed with no difference, waiting to be verified = black; closed short = red; closed over = yellow; verified = green.
 * A shift's report is the X report while it is ongoing and the Z report once it is closed. Complimentary receipts are shown at their value but count as
 * zero in the tallies; a bill settled to a staff member shows who will pay it. Seeing needs shifts.view; verifying needs shifts.verify.
 */
class ShiftDeskService
{
    public const STATES = [
        'ongoing' => ['label' => 'Ongoing', 'tone' => 'blue'],
        'closed' => ['label' => 'Closed, to verify', 'tone' => 'black'],
        'short' => ['label' => 'Shortage', 'tone' => 'red'],
        'over' => ['label' => 'Surplus', 'tone' => 'yellow'],
        'verified' => ['label' => 'Verified', 'tone' => 'green'],
    ];

    public static function state(Shift $s): string
    {
        if ($s->status !== 'closed') {
            return 'ongoing';
        }
        if ($s->review_status === 'verified') {
            return 'verified';
        }
        $result = $s->count_result ?: ((int) $s->variance_cents < 0 ? 'short' : ((int) $s->variance_cents > 0 ? 'over' : 'exact'));

        return $result === 'short' ? 'short' : ($result === 'over' ? 'over' : 'closed');
    }

    /** The money that was short or over, from what the POS said or, for older shifts, from the variance. */
    public static function difference(Shift $s): int
    {
        return $s->status === 'closed' ? (int) ($s->variance_cents ?? 0) : 0;
    }

    private function scope(User $u): Builder
    {
        $ids = $u->siteIds();

        return Shift::query()->when($ids !== null, fn ($q) => $q->whereIn('shifts.site_id', $ids));
    }

    private function need(User $by, string $perm): void
    {
        if (! $by->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    /** @param array<string, mixed> $f site_id, from, to (dates of opening), state, q (cashier) */
    public function listing(User $u, array $f): array
    {
        $this->need($u, 'shifts.view');
        $q = $this->scope($u)->when(! empty($f['site_id']), fn ($x) => $x->where('shifts.site_id', (int) $f['site_id']))
            ->when(! empty($f['from']), fn ($x) => $x->where('shifts.opened_at', '>=', $f['from'].' 00:00:00'))
            ->when(! empty($f['to']), fn ($x) => $x->where('shifts.opened_at', '<=', $f['to'].' 23:59:59'))
            ->when(! empty($f['q']), fn ($x) => $x->where('shifts.cashier', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $f['q']).'%'))
            ->orderByRaw("case when shifts.status = 'open' then 0 else 1 end")->orderByDesc('shifts.opened_at');
        $all = $q->limit(500)->get();
        $counts = array_fill_keys(array_keys(self::STATES), 0);
        foreach ($all as $s) {
            $counts[self::state($s)]++;
        }
        $rows = ! empty($f['state']) && isset(self::STATES[$f['state']]) ? $all->filter(fn ($s) => self::state($s) === $f['state'])->values() : $all;
        $sales = $this->shiftSales($rows);

        return ['rows' => $rows, 'counts' => $counts, 'sales' => $sales];
    }

    /** @return array<string, array{count: int, takings: int}> keyed "site:shift" */
    private function shiftSales($rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $out = [];
        $pay = SalePayment::query()->whereIn('site_id', $rows->pluck('site_id')->unique())->whereIn('pos_shift_id', $rows->pluck('pos_shift_id')->unique())
            ->selectRaw('site_id, pos_shift_id, sum(case when lower(coalesce(tender_label, \'\')) like \'complimentary%\' then 0 else amount_cents - refunded_cents end) as t, count(distinct pos_order_id) as c')->groupBy('site_id', 'pos_shift_id')->get();
        foreach ($pay as $p) {
            $out[$p->site_id.':'.$p->pos_shift_id] = ['count' => (int) $p->c, 'takings' => (int) $p->t];
        }

        return $out;
    }

    public function find(User $u, int $id): Shift
    {
        $this->need($u, 'shifts.view');

        return $this->scope($u)->where('shifts.id', $id)->firstOrFail();
    }

    /** What kind of receipt this is, so the totals can treat it properly. @return array{kind: string, who: ?string, label: ?string} */
    private function kindOf(Sale $s, $payments, $house): array
    {
        $h = $house->get($s->pos_order_id);
        $labels = $payments->pluck('tender_label')->map(fn ($l) => (string) $l);
        $named = function (string $prefix) use ($labels): ?string {
            $l = $labels->first(fn ($x) => str_starts_with(mb_strtolower($x), $prefix));

            return $l !== null && str_contains($l, ':') ? trim(substr($l, strpos($l, ':') + 1)) : null;
        };
        $has = fn (string $prefix) => $labels->contains(fn ($x) => str_starts_with(mb_strtolower($x), $prefix));
        if ($has('complimentary') || ($h && $h->kind === 'complimentary')) {
            return ['kind' => 'complimentary', 'who' => $h?->account_name ?: $named('complimentary'), 'label' => 'Complimentary / on the house'];
        }
        if ($has('staff to pay') || ($h && $h->kind === 'staff')) {
            return ['kind' => 'staff', 'who' => $h?->employee ?: $h?->account_name ?: $named('staff to pay'), 'label' => 'Staff to pay'];
        }

        return ['kind' => $s->status === 'voided' ? 'voided' : 'normal', 'who' => null, 'label' => null];
    }

    /**
     * Everything about one shift: the receipts, the payment modes, the cash drawer, the closing count and the totals. This is the X report while
     * the shift is ongoing and the Z report once it is closed.
     *
     * @return array<string, mixed>
     */
    public function report(Shift $s): array
    {
        $sales = Sale::where('site_id', $s->site_id)->where('pos_shift_id', $s->pos_shift_id)->orderBy('closed_at')->get();
        $orders = $sales->pluck('pos_order_id');
        $pays = SalePayment::where('site_id', $s->site_id)->where(fn ($q) => $q->where('pos_shift_id', $s->pos_shift_id)->orWhereIn('pos_order_id', $orders))->orderBy('paid_at')->get()->groupBy('pos_order_id');
        $house = HouseEntry::where('site_id', $s->site_id)->whereIn('pos_order_id', $orders)->where('type', 'charge')->get()->keyBy('pos_order_id');

        $receipts = [];
        $tot = ['count' => 0, 'subtotal' => 0, 'discount' => 0, 'fee' => 0, 'tax' => 0, 'total' => 0, 'comp_value' => 0, 'comp_count' => 0, 'staff_total' => 0, 'staff_count' => 0, 'voided' => 0, 'refunded' => 0];
        foreach ($sales as $sale) {
            $p = $pays->get($sale->pos_order_id, collect());
            $k = $this->kindOf($sale, $p, $house);
            $payable = $k['kind'] === 'complimentary' || $k['kind'] === 'voided' ? 0 : (int) $sale->total_cents;   // a complimentary receipt tallies as zero
            $receipts[] = ['sale' => $sale, 'kind' => $k['kind'], 'who' => $k['who'], 'label' => $k['label'], 'payable' => $payable, 'modes' => $p->pluck('tender_label')->map(fn ($l) => $l ?: '—')->unique()->values()->all()];
            if ($k['kind'] === 'voided') {
                $tot['voided']++;
                continue;
            }
            $tot['count']++;
            if ($k['kind'] === 'complimentary') {
                $tot['comp_count']++;
                $tot['comp_value'] += (int) $sale->total_cents;
                continue;
            }
            foreach (['subtotal', 'discount', 'fee', 'tax', 'total'] as $c) {
                $tot[$c] += (int) $sale->{$c.'_cents'};
            }
            $tot['refunded'] += (int) $sale->refunded_cents;
            if ($k['kind'] === 'staff') {
                $tot['staff_count']++;
                $tot['staff_total'] += (int) $sale->total_cents;
            }
        }

        // payment modes: what each way of paying brought in during this shift
        $modes = [];
        foreach (SalePayment::where('site_id', $s->site_id)->where('pos_shift_id', $s->pos_shift_id)->get()->groupBy(fn ($x) => $x->tender_label ?: $x->method) as $label => $rows) {
            $lc = mb_strtolower((string) $label);
            $modes[] = ['label' => (string) $label, 'count' => $rows->count(), 'amount' => (int) $rows->sum('amount_cents'), 'refunded' => (int) $rows->sum('refunded_cents'),
                'money' => ! (str_starts_with($lc, 'complimentary') || str_starts_with($lc, 'staff to pay') || $rows->first()->method === 'house')];
        }
        usort($modes, fn ($a, $b) => [! $a['money'], $a['label']] <=> [! $b['money'], $b['label']]);
        $moneyIn = array_sum(array_map(fn ($m) => $m['money'] ? $m['amount'] - $m['refunded'] : 0, $modes));

        $mv = DB::table('cash_movements')->where('site_id', $s->site_id)->where('pos_shift_id', $s->pos_shift_id)->orderBy('occurred_at')->get();
        $cashSales = (int) collect($modes)->filter(fn ($m) => strtolower($m['label']) === 'cash')->sum(fn ($m) => $m['amount'] - $m['refunded']);
        $deposits = (int) $mv->where('type', 'deposit')->sum('amount_cents');
        $withdrawals = (int) $mv->where('type', 'withdrawal')->sum('amount_cents');
        $expected = $s->status === 'closed' && $s->expected_cents !== null ? (int) $s->expected_cents : (int) $s->opening_cents + $cashSales + $deposits - $withdrawals;

        $entries = HouseEntry::where('site_id', $s->site_id)->where('pos_shift_id', $s->pos_shift_id)->whereNull('pos_order_id')->get();   // the shortage or surplus posted when the till closed

        return ['shift' => $s, 'kind' => $s->status === 'closed' ? 'Z' : 'X', 'state' => self::state($s), 'receipts' => $receipts, 'totals' => $tot, 'modes' => $modes, 'money_in' => $moneyIn, 'checklist' => $s->status === 'closed' ? $this->checklist($s, $modes) : null,
            'drawer' => ['opening' => (int) $s->opening_cents, 'cash_sales' => $cashSales, 'deposits' => $deposits, 'withdrawals' => $withdrawals, 'expected' => $expected, 'counted' => $s->counted_cents, 'difference' => self::difference($s)],
            'movements' => $mv, 'counts' => (array) ($s->counts ?? []), 'posted' => $entries];
    }

    /** One receipt, with its lines and payments. @return array<string, mixed> */
    public function receipt(User $u, Sale $sale): array
    {
        $this->need($u, 'shifts.view');
        abort_unless($u->canSeeSite($sale->site_id), 404);
        $pays = SalePayment::where('site_id', $sale->site_id)->where('pos_order_id', $sale->pos_order_id)->orderBy('paid_at')->get();
        $house = HouseEntry::where('site_id', $sale->site_id)->where('pos_order_id', $sale->pos_order_id)->where('type', 'charge')->get()->keyBy('pos_order_id');
        $k = $this->kindOf($sale, $pays, $house);
        $lines = SaleLine::where('sale_id', $sale->id)->orderBy('id')->get();
        if ($lines->isEmpty() && ! empty($sale->lines)) {
            $lines = collect($sale->lines)->map(fn ($l) => (object) ['name' => $l['name'] ?? '', 'qty' => $l['qty'] ?? 1, 'unit_cents' => $l['unit_price_cents'] ?? 0, 'total_cents' => $l['total_cents'] ?? 0, 'size' => $l['size'] ?? null]);
        }
        $shift = $sale->pos_shift_id ? Shift::where('site_id', $sale->site_id)->where('pos_shift_id', $sale->pos_shift_id)->first() : null;

        return ['sale' => $sale, 'kind' => $k['kind'], 'who' => $k['who'], 'label' => $k['label'], 'lines' => $lines, 'payments' => $pays, 'shift' => $shift,
            'payable' => $k['kind'] === 'complimentary' || $k['kind'] === 'voided' ? 0 : (int) $sale->total_cents];
    }

    // ------------------------------------------------------------ reconciling and accepting a closed shift

    private const CLEARING = ['mobile' => 'mobile_clearing', 'card' => 'card_clearing', 'cash' => 'cash_clearing', 'other' => 'other_clearing'];

    /** Which clearing account the money of a way of paying sits in. */
    private static function clearingKey(string $label): string
    {
        $l = mb_strtolower($label);

        return self::CLEARING[match (true) {
            (bool) preg_match('/m-?pesa|mobile|airtel|momo/', $l) => 'mobile',
            (bool) preg_match('/card|visa|master|pesapal|pos machine/', $l) => 'card',
            $l === 'cash' => 'cash',
            default => 'other',
        }];
    }

    /**
     * What must be checked before a closed shift can be accepted: every way of paying that brought in money other than cash (against the bank or M-Pesa),
     * and then the cash. Each line shows the system amount and, once decided, the decision.
     *
     * @return array{modes: list<array<string, mixed>>, cash: array<string, mixed>, done: bool, pending: list<string>}
     */
    public function checklist(Shift $s, ?array $modes = null): array
    {
        $modes ??= $this->report($s)['modes'];
        $recs = \App\Models\ShiftReconciliation::where('shift_id', $s->id)->get()->keyBy(fn ($r) => $r->kind.'|'.$r->mode_label);
        $lines = [];
        foreach ($modes as $m) {
            if (! $m['money'] || strtolower($m['label']) === 'cash') {
                continue;
            }
            $net = $m['amount'] - $m['refunded'];
            $lines[] = ['label' => $m['label'], 'system' => $net, 'rec' => $recs->get('mode|'.$m['label']), 'skip' => $net <= 0 && ! $recs->has('mode|'.$m['label'])];
        }
        $diff = self::difference($s);
        $cash = ['system' => $diff, 'rec' => $recs->get('cash|')];
        $pending = [];
        foreach ($lines as $l) {
            if (! $l['skip'] && ! $l['rec']) {
                $pending[] = $l['label'];
            }
        }
        if (! $cash['rec']) {
            $pending[] = 'Cash';
        }

        return ['modes' => $lines, 'cash' => $cash, 'done' => ! $pending, 'pending' => $pending];
    }

    private function open(User $by, Shift $s): Shift
    {
        $this->need($by, 'shifts.verify');
        abort_unless($by->canSeeSite($s->site_id), 404);
        $s = Shift::lockForUpdate()->findOrFail($s->id);
        if ($s->status !== 'closed') {
            throw new ApiError('An ongoing shift cannot be reconciled yet.', 'BAD_STATE', 409);
        }
        if ($s->review_status === 'verified') {
            throw new ApiError('This shift is already accepted.', 'BAD_STATE', 409);
        }

        return $s;
    }

    /**
     * Decide what to do about money that was not received: put it on a member of staff (they owe it) or write it off as an expense. Both post to the
     * ledger against the clearing account the money should have reached.
     */
    private function settleShortfall(User $by, Shift $s, \App\Models\ShiftReconciliation $rec, string $action, int $cents, ?int $employeeId, string $reason, string $label): void
    {
        $date = $s->closed_at ? \Illuminate\Support\Carbon::parse($s->closed_at)->toDateString() : now()->toDateString();
        if (AccountingService::isClosed($date)) {
            $date = now()->toDateString();
        }
        $clearing = ChartService::byKey(self::clearingKey($label))->id;
        if ($action === 'staff') {
            $emp = $employeeId ? \App\Models\Employee::find($employeeId) : null;
            if (! $emp) {
                BookingService::fail('employee_id', 'Choose the member of staff who will pay this.');
            }
            $debit = ChartService::byKey('staff_receivable')->id;
            $desc = 'Till shortage put on '.$emp->display_name.' (shift #'.$s->pos_shift_id.', '.$label.')';
        } else {
            $debit = ChartService::byKey('till_writeoff')->id;
            $desc = 'Till difference written off (shift #'.$s->pos_shift_id.', '.$label.')';
        }
        $je = app(AccountingService::class)->post($date, $desc, [['account' => $debit, 'debit' => $cents, 'credit' => 0, 'site' => $s->site_id, 'memo' => $reason ?: null], ['account' => $clearing, 'debit' => 0, 'credit' => $cents, 'site' => $s->site_id]],
            ['site_id' => $s->site_id, 'source_type' => 'shift_recon', 'source_id' => $rec->id, 'source_event' => $action, 'reason' => $reason ?: null, 'prepared_by' => $by->id]);
        $rec->update(['journal_entry_id' => $je?->id]);
        if ($action === 'staff') {
            \App\Models\StaffCharge::create(['site_id' => $s->site_id, 'employee_id' => $employeeId, 'amount_cents' => $cents, 'source' => 'till_shift', 'shift_id' => $s->id, 'reconciliation_id' => $rec->id, 'reason' => $reason ?: $desc, 'created_by' => $by->id, 'journal_entry_id' => $je?->id]);
        }
    }

    /**
     * Verify one way of paying against what the bank or M-Pesa shows.
     *
     * @param  array<string, mixed>  $in  action (match|staff|writeoff), received, employee_id, reason
     */
    public function verifyMode(User $by, Shift $s, string $label, array $in): Shift
    {
        return DB::transaction(function () use ($by, $s, $label, $in) {
            $s = $this->open($by, $s);
            $line = collect($this->checklist($s)['modes'])->firstWhere('label', $label) ?? BookingService::fail('mode', 'That way of paying is not part of this shift.');
            if ($line['rec']) {
                throw new ApiError($label.' is already verified.', 'BAD_STATE', 409);
            }
            $action = (string) ($in['action'] ?? 'match');
            $system = (int) $line['system'];
            $reason = trim((string) ($in['reason'] ?? ''));
            $received = $action === 'match' ? $system : BookingService::cents($in['received'] ?? null, 'received', true);
            $short = $system - $received;
            if ($action !== 'match' && $received < 0) {
                BookingService::fail('received', 'Enter the amount the bank or M-Pesa shows.');
            }
            $outcome = $short === 0 ? 'verified' : ($short < 0 ? 'over' : $action);
            if ($short > 0 && ! in_array($action, ['staff', 'writeoff'], true)) {
                BookingService::fail('action', 'The amount received is less than the system. Put the difference on a member of staff or write it off.');
            }
            if ($short !== 0 && mb_strlen($reason) < 3) {
                BookingService::fail('reason', 'Write what you found: why the amount differs.');
            }
            $rec = \App\Models\ShiftReconciliation::create(['shift_id' => $s->id, 'kind' => 'mode', 'mode_label' => $label, 'system_cents' => $system, 'received_cents' => $received, 'difference_cents' => $short, 'outcome' => $outcome,
                'employee_id' => $outcome === 'staff' ? (int) ($in['employee_id'] ?? 0) ?: null : null, 'reason' => $reason !== '' ? mb_substr($reason, 0, 250) : null, 'decided_by' => $by->id, 'decided_at' => now()]);
            if ($short > 0) {
                $this->settleShortfall($by, $s, $rec, $action, $short, (int) ($in['employee_id'] ?? 0) ?: null, $reason, $label);
            }
            Audit::record('shift.mode_verified', 'shift', $s->id, null, ['mode' => $label, 'system_cents' => $system, 'received_cents' => $received, 'outcome' => $outcome], $reason ?: null, $s->site_id);

            return $s;
        });
    }

    /**
     * Verify the cash again. Exact: confirm. Short: confirm the charge to a member of staff (the cashier unless someone else is chosen) or write it off.
     * Over: confirm with a note; the surplus stays in Money to be accounted for on the till.
     *
     * @param  array<string, mixed>  $in  action (verify|staff|writeoff), employee_id, reason
     */
    public function verifyCash(User $by, Shift $s, array $in): Shift
    {
        return DB::transaction(function () use ($by, $s, $in) {
            $s = $this->open($by, $s);
            if (\App\Models\ShiftReconciliation::where('shift_id', $s->id)->where('kind', 'cash')->exists()) {
                throw new ApiError('The cash is already verified.', 'BAD_STATE', 409);
            }
            $diff = self::difference($s);
            $action = (string) ($in['action'] ?? 'verify');
            $reason = trim((string) ($in['reason'] ?? ''));
            $employeeId = (int) ($in['employee_id'] ?? 0) ?: null;
            if ($diff < 0) {
                if (! in_array($action, ['staff', 'writeoff'], true)) {
                    BookingService::fail('action', 'The till was short. Confirm the charge to staff or write it off.');
                }
                if ($action === 'writeoff' && mb_strlen($reason) < 3) {
                    BookingService::fail('reason', 'Write why the shortage is being written off.');
                }
                $outcome = $action;
            } else {
                $outcome = $diff > 0 ? 'over' : 'verified';
                if ($diff > 0 && mb_strlen($reason) < 3) {
                    BookingService::fail('reason', 'Write what you found about the surplus.');
                }
            }
            $cashier = $this->cashierEmployee($s);
            $employeeId = $outcome === 'staff' ? ($employeeId ?: $cashier?->id) : null;
            $rec = \App\Models\ShiftReconciliation::create(['shift_id' => $s->id, 'kind' => 'cash', 'mode_label' => '', 'system_cents' => $diff, 'received_cents' => null, 'difference_cents' => $diff < 0 ? abs($diff) : 0, 'outcome' => $outcome,
                'employee_id' => $employeeId, 'reason' => $reason !== '' ? mb_substr($reason, 0, 250) : null, 'decided_by' => $by->id, 'decided_at' => now(),
                'till_reverse' => $outcome === 'writeoff' || ($outcome === 'staff' && $cashier && $employeeId !== $cashier->id)]);
            if ($diff < 0) {
                $this->settleShortfall($by, $s, $rec, $action, abs($diff), $employeeId, $reason, 'Cash');
            }
            Audit::record('shift.cash_verified', 'shift', $s->id, null, ['difference_cents' => $diff, 'outcome' => $outcome], $reason ?: null, $s->site_id);

            return $s;
        });
    }

    /** The HR record of the cashier: by the staff number the till sent, else by name when exactly one person has that name. */
    public function cashierEmployee(Shift $s): ?\App\Models\Employee
    {
        if (filled($s->cashier_code) && ($e = \App\Models\Employee::where('number', $s->cashier_code)->first())) {
            return $e;
        }
        $m = \App\Models\Employee::whereRaw('lower(display_name) = ?', [mb_strtolower(trim((string) $s->cashier))])->limit(2)->get();

        return $m->count() === 1 ? $m->first() : null;
    }

    /** Accept a closed shift once everything has been verified. */
    public function accept(User $by, Shift $s, ?string $note): Shift
    {
        return DB::transaction(function () use ($by, $s, $note) {
            $s = $this->open($by, $s);
            $list = $this->checklist($s);
            if (! $list['done']) {
                throw new ApiError('Verify first: '.implode(', ', $list['pending']).'.', 'NOT_VERIFIED', 409);
            }
            $note = trim((string) $note);
            $s->update(['review_status' => 'verified', 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => $note !== '' ? mb_substr($note, 0, 250) : null]);
            app(ShiftPostingService::class)->post($by, $s);       // the first financial step: the shift's sales go into the books
            Audit::record('shift.accepted', 'shift', $s->id, ['review_status' => 'pending'], ['review_status' => 'verified', 'difference_cents' => self::difference($s)], $note ?: null, $s->site_id);

            return $s;
        });
    }

    /**
     * Reopen an accepted shift: its sales entry is reversed and it goes back to waiting for acceptance. The decisions stay, so it can be accepted again.
     */
    public function reopen(User $by, Shift $s, string $reason): Shift
    {
        return DB::transaction(function () use ($by, $s, $reason) {
            $this->need($by, 'shifts.verify');
            abort_unless($by->canSeeSite($s->site_id), 404);
            $s = Shift::lockForUpdate()->findOrFail($s->id);
            $reason = trim($reason);
            if ($s->review_status !== 'verified') {
                throw new ApiError('Only an accepted shift can be reopened.', 'BAD_STATE', 409);
            }
            if (mb_strlen($reason) < 3) {
                BookingService::fail('reason', 'Write why the shift is being reopened.');
            }
            $posting = app(ShiftPostingService::class);
            $posting->voidStaffBills($s);
            $posting->reverse($by, $posting->standing($s), $reason);
            $s->update(['review_status' => 'pending', 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null]);
            Audit::record('shift.reopened', 'shift', $s->id, ['review_status' => 'verified'], ['review_status' => 'pending'], $reason, $s->site_id);

            return $s;
        });
    }

    /**
     * Undo one decision (a mode or the cash): its journal is reversed, a charge put on staff is cancelled and the decision is dropped so it can be made again.
     * The shift must not be accepted. A cash write-off that already reached the till is put back on the cashier's account there.
     */
    public function undoDecision(User $by, Shift $s, int $reconciliationId, string $reason): Shift
    {
        return DB::transaction(function () use ($by, $s, $reconciliationId, $reason) {
            $s = $this->open($by, $s);
            $reason = trim($reason);
            if (mb_strlen($reason) < 3) {
                BookingService::fail('reason', 'Write why the decision is being undone.');
            }
            $rec = \App\Models\ShiftReconciliation::where('shift_id', $s->id)->where('id', $reconciliationId)->first() ?? throw new ApiError('That decision was not found.', 'NOT_FOUND', 404);
            $charge = \App\Models\StaffCharge::where('reconciliation_id', $rec->id)->first();
            if ($charge && ($charge->status !== 'open' || (int) $charge->recovered_cents > 0 || \App\Models\StaffChargeDeduction::where('staff_charge_id', $charge->id)->where('status', 'planned')->exists())) {
                throw new ApiError('This charge is already being taken through payroll (or was paid or waived), so it cannot be undone here. Undo that first.', 'BAD_STATE', 409);
            }
            if ($rec->journal_entry_id) {
                app(ShiftPostingService::class)->reverse($by, \App\Models\JournalEntry::find($rec->journal_entry_id), $reason);
            }
            if ($charge) {
                $charge->update(['status' => 'voided', 'reconciliation_id' => null]);
            }
            if ($rec->kind === 'cash' && $rec->till_reverse) {
                DB::table('till_reinstatements')->insert(['site_id' => $s->site_id, 'pos_shift_id' => $s->pos_shift_id, 'reconciliation_id' => $rec->id, 'amount_cents' => (int) $rec->difference_cents, 'created_at' => now()]);
            }
            Audit::record('shift.decision_undone', 'shift', $s->id, ['kind' => $rec->kind, 'mode' => $rec->mode_label, 'outcome' => $rec->outcome, 'difference_cents' => (int) $rec->difference_cents], null, $reason, $s->site_id);
            $rec->delete();

            return $s;
        });
    }
}
