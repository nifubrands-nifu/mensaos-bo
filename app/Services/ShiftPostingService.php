<?php

namespace App\Services;

use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SalePayment;
use App\Models\Shift;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * Accepting a till shift is the first financial step: the shift's sales go into the books here, split over the standard accounts.
 *
 * Debits: what was paid by each tender (cash, M-Pesa, card and other go to their clearing accounts; a staff bill to Staff owing the business; a
 * complimentary receipt to Complimentary items; money owed by a house account to Other clearing, where the customer account moves it on),
 * and the discounts given. Credits: sales by category (food, beverage, bar, other), service charge income and output VAT. A cash surplus is
 * held as Money to be accounted for. The shift is posted once; accepting it again after it was reopened posts it afresh.
 */
class ShiftPostingService
{
    public const SOURCE = 'shift_sales';

    /** Which sales account a menu category belongs to. */
    public static function revenueKey(?string $category): string
    {
        $c = mb_strtolower(trim((string) $category));

        return match (true) {
            $c === '' => 'other_sales',
            (bool) preg_match('/\b(bar|beer|beers|wine|wines|spirit|spirits|liquor|whisk(e)?y|vodka|gin|rum|cocktail|cocktails|alcohol|lager|cider|brandy|tequila)\b/', $c) => 'alcohol_sales',
            (bool) preg_match('/drink|beverage|juice|soda|water|coffee|tea|soft|smoothie|milkshake|shake/', $c) => 'beverage_sales',
            (bool) preg_match('/food|meal|kitchen|breakfast|lunch|dinner|burger|pizza|grill|snack|starter|main|dessert|salad|soup|side|pasta|chicken|fish|nyama/', $c) => 'food_sales',
            default => 'other_sales',
        };
    }

    private static function tenderKey(?string $method, ?string $label): string
    {
        $l = mb_strtolower(trim((string) $label));
        $m = mb_strtolower(trim((string) $method));

        return match (true) {
            str_starts_with($l, 'complimentary') => 'complimentary',
            str_starts_with($l, 'staff to pay') => 'staff_receivable',
            $m === 'house' => 'other_clearing',
            (bool) preg_match('/m-?pesa|mobile|wallet|airtel|momo/', $m.' '.$l) => 'mobile_clearing',
            (bool) preg_match('/card|visa|master|amex|pesapal|pos machine/', $m.' '.$l) => 'card_clearing',
            str_contains($m.' '.$l, 'cash') => 'cash_clearing',
            default => 'other_clearing',
        };
    }

    /** The signed (debit minus credit) amount for each account key that this shift's sales and surplus make. @return array<string, int> */
    public function journal(Shift $s): array
    {
        $sales = Sale::where('site_id', $s->site_id)->where('pos_shift_id', $s->pos_shift_id)->where('status', 'closed')->get();
        $lines = SaleLine::whereIn('sale_id', $sales->pluck('id'))->get()->groupBy('sale_id');
        $pays = SalePayment::where('site_id', $s->site_id)->whereIn('pos_order_id', $sales->pluck('pos_order_id'))->get()->groupBy('pos_order_id');
        $t = [];
        $add = function (string $k, int $v) use (&$t) {
            if ($v !== 0) {
                $t[$k] = ($t[$k] ?? 0) + $v;
            }
        };
        foreach ($sales as $x) {
            $total = (int) $x->total_cents;
            $net = $total - (int) $x->refunded_cents;
            if ($total <= 0 || $net <= 0) {
                continue;
            }
            $f = $net / $total;
            $tax = (int) round($x->tax_cents * $f);
            $fee = (int) round($x->fee_cents * $f);
            $disc = (int) round($x->discount_cents * $f);
            $revenue = $net - $tax - $fee + $disc;                       // before the discount
            $add('discounts', $disc);
            $add('vat_out', -$tax);
            $add('service_charge_income', -$fee);
            // sales by category, in proportion to the lines; the last takes the rounding
            $weights = [];
            foreach ($lines->get($x->id, collect()) as $l) {
                $weights[self::revenueKey($l->category)] = ($weights[self::revenueKey($l->category)] ?? 0) + max(0, (int) $l->total_cents);
            }
            $sum = array_sum($weights);
            if ($sum <= 0) {
                $weights = ['other_sales' => 1];
                $sum = 1;
            }
            $left = $revenue;
            $keys = array_keys($weights);
            foreach ($keys as $i => $k) {
                $part = $i === count($keys) - 1 ? $left : (int) round($revenue * $weights[$k] / $sum);
                $left -= $part;
                $add($k, -$part);
            }
            // what was paid, by tender; whatever is left is owed by the way the receipt was settled
            $paid = 0;
            foreach ($pays->get($x->pos_order_id, collect()) as $p) {
                $v = (int) $p->amount_cents - (int) $p->refunded_cents;
                $paid += $v;
                $add(self::tenderKey($p->method, $p->tender_label), $v);
            }
            $add('other_clearing', $net - $paid);
        }
        if ((int) $s->surplus_cents > 0 && $s->review_status !== null) {
            $add('cash_clearing', (int) $s->surplus_cents);
            $add('till_surplus', -(int) $s->surplus_cents);
        }

        return $t;
    }

    /** Post the shift's sales. Dated the day the shift closed (today if that month is closed). */
    public function post(User $by, Shift $s): ?JournalEntry
    {
        $t = $this->journal($s);
        $lines = [];
        foreach ($t as $key => $v) {
            $rc = app(DimensionService::class)->revenueCentre($key);
            $lines[] = ['account' => ChartService::byKey($key)->id, 'debit' => $v > 0 ? $v : 0, 'credit' => $v < 0 ? -$v : 0, 'site' => $s->site_id] + ($rc ? ['dims' => ['revenue_centre_id' => $rc]] : []);
        }
        $date = $s->closed_at ? \Illuminate\Support\Carbon::parse($s->closed_at)->toDateString() : now()->toDateString();
        if (AccountingService::isClosed($date)) {
            $date = now()->toDateString();
        }
        $n = JournalEntry::where('source_type', self::SOURCE)->where('source_id', $s->id)->count();

        $je = app(AccountingService::class)->post($date, 'Sales of till shift #'.$s->pos_shift_id.' ('.($s->cashier ?: 'till').')', $lines,
            ['site_id' => $s->site_id, 'source_type' => self::SOURCE, 'source_id' => $s->id, 'source_event' => $n ? 'accepted#'.($n + 1) : 'accepted', 'prepared_by' => $by->id]);
        $this->staffBills($by, $s, $je);

        return $je;
    }

    /** A bill settled to a member of staff is owed by them: it becomes a staff charge that payroll can take. Matched to HR by name; one that cannot be matched is left on the staff account only. */
    private function staffBills(User $by, Shift $s, ?JournalEntry $je): void
    {
        $orders = SalePayment::where('site_id', $s->site_id)->where('pos_shift_id', $s->pos_shift_id)->whereRaw("lower(coalesce(tender_label, '')) like 'staff to pay%'")->get()->groupBy('pos_order_id');
        foreach ($orders as $order => $pays) {
            $cents = (int) $pays->sum(fn ($p) => $p->amount_cents - $p->refunded_cents);
            $h = \App\Models\HouseEntry::where('site_id', $s->site_id)->where('pos_order_id', $order)->where('type', 'charge')->first();
            $label = (string) $pays->first()->tender_label;
            $who = $h?->employee ?: $h?->account_name ?: (str_contains($label, ':') ? trim(substr($label, strpos($label, ':') + 1)) : '');
            $emp = $who !== '' ? \App\Models\Employee::whereRaw('lower(display_name) = ?', [mb_strtolower($who)])->limit(2)->get() : collect();
            $reason = 'Staff bill, receipt #'.$order.' (shift #'.$s->pos_shift_id.')';
            if ($cents <= 0 || $emp->count() !== 1 || \App\Models\StaffCharge::where('shift_id', $s->id)->where('source', 'staff_bill')->where('reason', $reason)->whereIn('status', ['open', 'recovered'])->exists()) {
                continue;
            }
            \App\Models\StaffCharge::create(['site_id' => $s->site_id, 'employee_id' => $emp->first()->id, 'amount_cents' => $cents, 'source' => 'staff_bill', 'shift_id' => $s->id, 'reason' => $reason, 'created_by' => $by->id, 'journal_entry_id' => $je?->id]);
        }
    }

    /** Reopening a shift cancels the staff-bill charges it made, unless payroll has already started taking them. */
    public function voidStaffBills(Shift $s): void
    {
        $rows = \App\Models\StaffCharge::where('shift_id', $s->id)->where('source', 'staff_bill')->where('status', 'open')->get();
        foreach ($rows as $c) {
            if ((int) $c->recovered_cents > 0 || \App\Models\StaffChargeDeduction::where('staff_charge_id', $c->id)->where('status', 'planned')->exists()) {
                throw new ApiError('A staff bill from this shift is already being taken through payroll. Undo that first.', 'BAD_STATE', 409);
            }
        }
        if (\App\Models\StaffCharge::where('shift_id', $s->id)->where('source', 'staff_bill')->whereIn('status', ['recovered', 'waived'])->exists()) {
            throw new ApiError('A staff bill from this shift was already paid back or waived, so the shift cannot be reopened.', 'BAD_STATE', 409);
        }
        foreach ($rows as $c) {
            $c->update(['status' => 'voided']);
        }
    }

    /** Take back a journal with a mirror entry (the person undoing it needs shifts.verify, which is checked by the caller). */
    public function reverse(User $by, ?JournalEntry $e, string $reason): ?JournalEntry
    {
        if (! $e || $e->status !== 'posted' || JournalEntry::where('reverses_id', $e->id)->exists()) {
            return null;
        }
        $lines = $e->lines->map(fn ($l) => ['account' => $l->gl_account_id, 'debit' => $l->credit_cents, 'credit' => $l->debit_cents, 'site' => $l->site_id, 'memo' => $l->memo, 'dims' => array_filter(array_intersect_key($l->getAttributes(), \App\Models\JournalLine::DIMENSIONS), fn ($v) => $v !== null)])->all();
        $r = app(AccountingService::class)->post(now()->toDateString(), 'Reversal of '.$e->number.': '.$e->description, $lines,
            ['reverses_id' => $e->id, 'prepared_by' => $by->id, 'reason' => $reason, 'site_id' => $e->site_id, 'source_type' => 'shift_undo', 'source_id' => $e->id, 'source_event' => 'reversal']);
        Audit::record('journal.reverse', 'journal_entry', $e->id, ['number' => $e->number], ['reversal' => $r?->number], $reason);

        return $r;
    }

    /** The shift's sales entry that is still standing, if any. */
    public function standing(Shift $s): ?JournalEntry
    {
        return JournalEntry::where('source_type', self::SOURCE)->where('source_id', $s->id)->where('status', 'posted')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('journal_entries as r')->whereColumn('r.reverses_id', 'journal_entries.id'))->orderByDesc('id')->first();
    }
}
