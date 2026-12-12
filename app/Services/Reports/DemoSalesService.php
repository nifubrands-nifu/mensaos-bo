<?php

namespace App\Services\Reports;

use App\Models\Employee;
use App\Models\Site;
use App\Services\Ingestor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Demo trading history for viewing the reports. It goes through the same Ingestor the tills use, so what you see is
 * what real synced sales would look like. Everything it writes is in the demo id range (from 9,000,000), so it can be
 * removed again without touching real data.
 */
final class DemoSalesService
{
    public const BASE = 9_000_000;

    private const MENU = [
        ['Grilled Chicken', 'Mains', 1450], ['Beef Burger', 'Mains', 1200], ['Fish & Chips', 'Mains', 1350], ['Margherita Pizza', 'Mains', 1100], ['Pasta Alfredo', 'Mains', 1250], ['Nyama Choma Platter', 'Mains', 2200],
        ['Caesar Salad', 'Starters', 800], ['Samosas', 'Starters', 500], ['Soup of the Day', 'Starters', 600],
        ['Cheesecake', 'Desserts', 700], ['Ice Cream', 'Desserts', 450],
        ['Soda', 'Drinks', 200], ['Fresh Juice', 'Drinks', 350], ['Coffee', 'Drinks', 300], ['Tusker Lager', 'Beer', 400], ['House Wine (glass)', 'Wine', 650], ['Gin & Tonic', 'Spirits', 700],
    ];

    private const WAITERS = ['James', 'Lily', 'Kerry', 'Eugene', 'Amina'];

    private const HOURS = [8 => 2, 9 => 3, 10 => 3, 11 => 5, 12 => 12, 13 => 14, 14 => 9, 15 => 4, 16 => 4, 17 => 6, 18 => 10, 19 => 15, 20 => 16, 21 => 12, 22 => 6];

    public function __construct(private readonly Ingestor $ingestor) {}

    /** @return Site[] */
    public function sites(?array $codes): array
    {
        $q = Site::where('is_active', true);
        if ($codes) {
            $q->whereIn('code', $codes);
        }
        $sites = $q->orderBy('id')->get()->all();
        if (! $sites && ! $codes) {
            foreach ([['DEMO-RESTO', 'Demo Restaurant'], ['DEMO-BAR', 'Demo Bar & Grill']] as [$c, $n]) {
                $sites[] = Site::firstOrCreate(['code' => $c], ['name' => $n, 'timezone' => 'Africa/Nairobi', 'currency' => 'KES', 'is_active' => true]);
            }
        }

        return $sites;
    }

    /** @return array{orders: int, voids: int, refunds: int, shifts: int} */
    public function run(Site $site, int $siteIndex, int $days, int $seed = 7): array
    {
        mt_srand($seed + $site->id);
        $tz = $site->timezone ?: 'UTC';
        $base = self::BASE + $siteIndex * 1_000_000;
        $oid = $base;
        $pid = $base;
        $evs = [];
        $n = ['orders' => 0, 'voids' => 0, 'refunds' => 0, 'shifts' => 0];
        $codes = Employee::whereNotNull('number')->limit(4)->pluck('number')->all();
        $hours = [];
        foreach (self::HOURS as $h => $w) {
            for ($i = 0; $i < $w; $i++) {
                $hours[] = $h;
            }
        }
        $ev = function (string $type, Carbon $at, array $p) use (&$evs, $site) {
            $evs[] = ['event_id' => 'demo-'.$site->id.'-'.$type.'-'.md5(json_encode($p)), 'type' => $type, 'occurred_at' => $at->copy()->utc()->toIso8601String(), 'payload' => $p];
        };
        for ($d = $days - 1; $d >= 0; $d--) {
            $day = Carbon::now($tz)->startOfDay()->subDays($d);
            $dow = $day->dayOfWeekIso;
            $volume = (int) round((22 + ($dow >= 5 ? 20 : 0) + ($dow === 1 ? -8 : 0)) * (0.8 + mt_rand(0, 40) / 100) * (1 + ($days - $d) / ($days * 3)));   // a gentle upward trend
            foreach ([['Morning', 8, 15], ['Evening', 15, 23]] as $si => [$label, $from, $to]) {
                $shiftId = $base + $d * 10 + $si + 1;
                $cashier = self::WAITERS[($d + $si) % 3];
                $open = $day->copy()->setTime($from, 0);
                $close = $day->copy()->setTime($to, 5);
                if ($close->gt(now())) {
                    $close = null;
                }
                $opening = 500000;
                $cashSales = 0;
                $ev('shift.opened', $open, ['shift_id' => $shiftId, 'cashier' => $cashier, 'opened_at' => $open->utc()->toIso8601String(), 'opening_cents' => $opening]);
                $open->setTimezone($tz);
                $count = (int) round($volume * ($si ? 0.62 : 0.38));
                for ($k = 0; $k < $count; $k++) {
                    $h = $hours[mt_rand(0, count($hours) - 1)];
                    if ($h < $from || $h >= $to) {
                        $h = $from + mt_rand(0, $to - $from - 1);
                    }
                    $at = $day->copy()->setTime($h, mt_rand(0, 59), mt_rand(0, 59));
                    if ($at->gt(now())) {
                        continue;
                    }
                    $oid++;
                    $type = ['dine_in', 'dine_in', 'dine_in', 'dine_in', 'dine_in', 'takeout', 'takeout', 'delivery'][mt_rand(0, 7)];
                    $guests = $type === 'dine_in' ? mt_rand(1, 6) : 1;
                    $lines = [];
                    $sub = 0;
                    for ($l = 0, $nl = mt_rand(1, 2 + $guests); $l < $nl; $l++) {
                        [$name, $cat, $price] = self::MENU[mt_rand(0, count(self::MENU) - 1)];
                        $qty = mt_rand(1, 2);
                        $lines[] = ['name' => $name, 'sku' => strtoupper(substr(md5($name), 0, 6)), 'category' => $cat, 'qty' => $qty, 'unit_price_cents' => $price * 10, 'total_cents' => $price * 10 * $qty];
                        $sub += $price * 10 * $qty;
                    }
                    $waiter = self::WAITERS[mt_rand(0, count(self::WAITERS) - 1)];
                    $voided = mt_rand(1, 100) <= 3;
                    $disc = ! $voided && mt_rand(1, 100) <= 9 ? (int) (round($sub * [0.05, 0.1, 0.15, 0.2][mt_rand(0, 3)] / 10) * 10) : 0;
                    $fee = $type === 'delivery' ? 15000 : 0;
                    $total = $sub - $disc + $fee;
                    $tax = (int) round($total * 16 / 116);
                    $closedAt = $at->copy()->addMinutes(mt_rand(25, 70));
                    $payload = ['order_id' => $oid, 'order_type' => $type, 'waiter' => $waiter, 'table' => $type === 'dine_in' ? 'T'.mt_rand(1, 14) : null, 'shift_id' => $shiftId, 'guests' => $guests, 'opened_at' => $at->copy()->utc()->toIso8601String(),
                        'closed_at' => $closedAt->copy()->utc()->toIso8601String(), 'currency' => $site->currency, 'subtotal_cents' => $sub, 'discount_cents' => $disc, 'fee_cents' => $fee, 'tax_cents' => $tax, 'total_cents' => $total, 'lines' => $lines];
                    if ($voided) {
                        $ev('order.closed', $closedAt, $payload);
                        $ev('void.recorded', $closedAt->copy()->addMinute(), ['ref' => 'order:'.$oid, 'scope' => 'order', 'order_id' => $oid, 'item' => 'Whole order', 'qty' => 1, 'value_cents' => mt_rand(800, 6000), 'reason' => 'Customer left', 'voided_by' => $waiter, 'posted_by' => $waiter, 'posted_at' => $closedAt->copy()->utc()->toIso8601String(), 'voided_at' => $closedAt->copy()->addMinute()->utc()->toIso8601String(), 'stock_effect' => 'Nothing written off', 'writes_off' => false]);
                        $ev('order.voided', $closedAt->copy()->addMinute(), ['order_id' => $oid, 'voided_at' => $closedAt->copy()->addMinute()->utc()->toIso8601String(), 'reason' => ['Customer left', 'Wrong order', 'Kitchen error'][mt_rand(0, 2)], 'waiter' => $waiter]);
                        $n['voids']++;

                        continue;
                    }
                    $ev('order.closed', $closedAt, $payload);
                    $n['orders']++;
                    if (mt_rand(1, 100) <= 12) {
                        $tenders = [['cash', 'Cash', intdiv($total, 2)], ['card', 'Card', $total - intdiv($total, 2)]];
                    } else {
                        $one = [['cash', 'Cash'], ['card', 'Card'], ['card', 'Card'], ['mobile', 'M-Pesa'], ['mobile', 'M-Pesa']][mt_rand(0, 4)];
                        $tenders = [[$one[0], $one[1], $total]];
                    }
                    foreach ($tenders as $t) {
                        $pid++;
                        $method = $t[0];
                        $label = $t[1];
                        $ev('payment.succeeded', $closedAt, ['payment_id' => $pid, 'order_id' => $oid, 'method' => $method, 'tender_label' => $label, 'amount_cents' => $t[2], 'shift_id' => $shiftId, 'paid_at' => $closedAt->copy()->utc()->toIso8601String()]);
                        if ($method === 'cash') {
                            $cashSales += $t[2];
                        }
                        if (mt_rand(1, 100) <= 2 && $t[2] > 100000) {
                            $ref = (int) (round($t[2] * 0.3 / 10) * 10);
                            $ev('refund.issued', $closedAt->copy()->addMinutes(20), ['refund_id' => $pid, 'payment_id' => $pid, 'order_id' => $oid, 'amount_cents' => $ref]);
                            $n['refunds']++;
                        }
                    }
                    $this->extras($ev, $site, $oid, $closedAt, $lines, $type, $waiter, $total, $method ?? 'cash');
                    if (mt_rand(1, 100) <= 2) {
                        $ev('house.charge', $closedAt, ['entry_id' => $oid, 'amount_cents' => (int) (round($total / 10) * 10), 'account_code' => 'STAFF', 'account_name' => 'Staff account', 'kind' => 'staff', 'employee' => $waiter, 'order_id' => $oid, 'at' => $closedAt->copy()->utc()->toIso8601String()]);
                    }
                }
                if (mt_rand(1, 100) <= 60) {
                    $ev('cash.movement', $open->copy()->addHours(2), ['movement_id' => $shiftId * 10 + 1, 'shift_id' => $shiftId, 'type' => 'withdrawal', 'amount_cents' => mt_rand(5, 30) * 10000, 'reason' => ['Supplier paid in cash', 'Ice and charcoal', 'Taxi for staff', 'Cleaning supplies'][mt_rand(0, 3)]]);
                }
                if (mt_rand(1, 100) <= 20) {
                    $ev('cash.movement', $open->copy()->addHours(1), ['movement_id' => $shiftId * 10 + 2, 'shift_id' => $shiftId, 'type' => 'deposit', 'amount_cents' => 200000, 'reason' => 'Extra float']);
                }
                if ($close) {
                    $expected = $opening + $cashSales;
                    $var = mt_rand(1, 100) <= 70 ? 0 : mt_rand(-1500, 800) * 10;
                    $ev('shift.closed', $close, ['shift_id' => $shiftId, 'cashier' => $cashier, 'closed_at' => $close->copy()->utc()->toIso8601String(), 'expected_cents' => $expected, 'counted_cents' => $expected + $var, 'variance_cents' => $var]);
                    $n['shifts']++;
                }
                foreach (array_slice($codes, $si * 2, 2) as $ci => $code) {
                    $sid = 'demo-'.$site->id.'-'.$d.'-'.$si.'-'.$ci;
                    $in = $open->copy()->addMinutes(mt_rand(-10, 15));
                    $ev('attendance.clock_in', $in, ['session_id' => $sid, 'employee_code' => $code, 'at' => $in->copy()->utc()->toIso8601String()]);
                    if ($close) {
                        $out = $close->copy()->addMinutes(mt_rand(-5, 25));
                        $ev('attendance.clock_out', $out, ['session_id' => $sid, 'employee_code' => $code, 'at' => $out->copy()->utc()->toIso8601String()]);
                    }
                }
            }
        }
        foreach (array_chunk($evs, 400) as $chunk) {
            $this->ingestor->ingest($site, 'DEMO', $chunk);
        }

        return $n;
    }

    private const CHEFS = [['Chef Otieno', 'CH1'], ['Chef Wanjiru', 'CH2'], ['Chef Musa', 'CH3']];

    /** Tips, write-offs, chef production and fiscal receipts for one closed order. */
    private function extras(\Closure $ev, Site $site, int $oid, Carbon $closedAt, array $lines, string $type, string $waiter, int $total, string $method): void
    {
        $utc = fn (Carbon $c) => $c->copy()->utc()->toIso8601String();
        if (mt_rand(1, 100) <= 35) {
            $kind = mt_rand(1, 100) <= 90 ? 'tip' : 'charity';
            $ev('tip.recorded', $closedAt->copy()->addMinutes(2), ['tip_id' => $oid, 'order_id' => $oid, 'payment_id' => $oid, 'kind' => $kind, 'method' => $method, 'tender_label' => ucfirst($method), 'amount_cents' => max(1000, (int) (round($total * mt_rand(5, 12) / 100 / 10) * 10)),
                'currency' => $site->currency, 'waiter' => $waiter, 'recorded_by' => $waiter, 'at' => $utc($closedAt->copy()->addMinutes(2))]);
            if (mt_rand(1, 100) <= 4) {
                $ev('tip.cancelled', $closedAt->copy()->addMinutes(9), ['tip_id' => $oid, 'voided_at' => $utc($closedAt->copy()->addMinutes(9)), 'reason' => 'Entered twice']);
            }
        }
        if (count($lines) > 1 && mt_rand(1, 100) <= 12) {
            $bearer = ['house', 'employee', 'employee', 'waiter'][mt_rand(0, 3)];
            $l = $lines[0];
            $ev('writeoff.recorded', $closedAt->copy()->subMinutes(10), ['line_id' => $oid * 10, 'order_id' => $oid, 'source' => 'deleted', 'item' => $l['name'], 'sku' => $l['sku'], 'category' => $l['category'], 'qty' => 1, 'value_cents' => $l['unit_price_cents'],
                'reason' => ['Spoiled or dropped', 'Quality complaint', 'Other'][mt_rand(0, 2)], 'bearer_type' => $bearer, 'bearer' => $bearer === 'house' ? null : ($bearer === 'waiter' ? $waiter : ['Eugene', 'Amina', 'Lily'][mt_rand(0, 2)]), 'by' => 'Kerry', 'order_type' => $type, 'currency' => $site->currency, 'at' => $utc($closedAt->copy()->subMinutes(10))]);
        }
        if (mt_rand(1, 100) <= 70) {
            foreach ($lines as $k => $l) {
                [$chef, $code] = self::CHEFS[mt_rand(0, 2)];
                $ready = $closedAt->copy()->subMinutes(mt_rand(5, 20));
                $ev('kitchen.prepared', $ready, ['line_id' => $oid * 10 + $k + 1, 'order_id' => $oid, 'item' => $l['name'], 'qty' => $l['qty'], 'chef' => $chef, 'chef_code' => $code, 'cooking_at' => $utc($ready->copy()->subMinutes(mt_rand(4, 18))), 'ready_at' => $utc($ready)]);
            }
        }
        if (mt_rand(1, 100) <= 80) {
            $st = mt_rand(1, 100) <= 92 ? 'submitted' : 'failed';
            $ev('fiscal.receipt', $closedAt->copy()->addMinute(), ['receipt_id' => $oid, 'order_id' => $oid, 'plugin_id' => 'etims', 'status' => $st, 'attempts' => 1, 'reference' => $st === 'submitted' ? 'KRA-'.$oid : null, 'error' => $st === 'failed' ? 'Gateway timeout' : null,
                'created_at' => $utc($closedAt), 'submitted_at' => $st === 'submitted' ? $utc($closedAt->copy()->addMinute()) : null, 'at' => $utc($closedAt->copy()->addMinute())]);
        }
    }

    /** Remove everything the demo wrote (the demo id range only). */
    public function wipe(): int
    {
        $c = 0;
        $c += DB::table('sales')->where('pos_order_id', '>=', self::BASE)->where('pos_order_id', '<', self::BASE + 100_000_000)->delete();
        $c += DB::table('sale_payments')->where('pos_payment_id', '>=', self::BASE)->where('pos_payment_id', '<', self::BASE + 100_000_000)->delete();
        $c += DB::table('sale_refunds')->where('pos_refund_id', '>=', self::BASE)->where('pos_refund_id', '<', self::BASE + 100_000_000)->delete();
        $c += DB::table('shifts')->where('pos_shift_id', '>=', self::BASE)->where('pos_shift_id', '<', self::BASE + 100_000_000)->delete();
        $c += DB::table('cash_movements')->where('pos_movement_id', '>=', self::BASE * 10)->where('pos_movement_id', '<', (self::BASE + 100_000_000) * 10)->delete();
        $c += DB::table('house_entries')->where('pos_entry_id', '>=', self::BASE)->where('pos_entry_id', '<', self::BASE + 100_000_000)->delete();
        $c += DB::table('attendance_records')->where('source_ref', 'like', 'demo-%')->delete();
        $r = [self::BASE, self::BASE + 100_000_000];
        $c += DB::table('tips')->whereBetween('pos_tip_id', $r)->delete();
        $c += DB::table('pos_voids')->whereBetween('pos_order_id', $r)->delete();
        $c += DB::table('pos_write_offs')->whereBetween('pos_order_id', $r)->delete();
        $c += DB::table('chef_productions')->whereBetween('pos_line_id', [self::BASE, (self::BASE + 100_000_000) * 10])->delete();
        $c += DB::table('fiscal_receipts')->whereBetween('pos_receipt_id', $r)->delete();
        $c += DB::table('pos_events')->where('event_id', 'like', 'demo-%')->delete();

        return $c;
    }
}
