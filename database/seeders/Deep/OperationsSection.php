<?php

namespace Database\Seeders\Deep;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Demo data for the newer screens: shift types on the rota, waiter teams, upsell rules, and purchase documents at every stage of the
 * Purchase process board (orders awaiting approval or goods, invoices entered, disputed, overdue). Runs once on top of the other sections.
 */
class OperationsSection implements Section
{
    public static function key(): string
    {
        return 'operations';
    }

    public static function run(Ctx $c): void
    {
        $owner = $c->owner();
        $site = $c->site();

        $c->step('shift types', function () use ($c) {
            if (! $c->has('shift_types') || $c->count('shift_types') > 0) {
                return;
            }
            foreach ([['Morning', '07:00', '15:00', 30, '#e0a526'], ['Afternoon', '11:00', '19:00', 30, '#4a7c59'], ['Evening', '15:00', '23:00', 30, '#3a6ea5'], ['Night', '22:00', '06:00', 60, '#6b4c9a']] as [$n, $s, $e, $b, $col]) {
                $c->ins('shift_types', ['site_id' => null, 'name' => $n, 'start_time' => $s, 'end_time' => $e, 'break_minutes' => $b, 'color' => $col, 'is_active' => true]);
            }
            // Link the demo rota to the shift types where the times match, and add open shifts to fill next week.
            $types = DB::table('shift_types')->get()->keyBy(fn ($t) => $t->start_time.'-'.$t->end_time);
            foreach (DB::table('rota_shifts')->whereNull('shift_type_id')->get() as $r) {
                $t = $types->get($r->start_time.'-'.$r->end_time);
                $t && DB::table('rota_shifts')->where('id', $r->id)->update(['shift_type_id' => $t->id]);
            }
            $next = Carbon::now()->startOfWeek()->addWeek();
            foreach ([0, 1, 2, 3, 4, 5, 6] as $d) {
                $t = DB::table('shift_types')->where('name', $d % 2 ? 'Evening' : 'Morning')->first();
                $t && $c->ins('rota_shifts', ['site_id' => $site, 'employee_id' => null, 'shift_type_id' => $t->id, 'work_date' => $next->copy()->addDays($d)->toDateString(), 'start_time' => $t->start_time, 'end_time' => $t->end_time,
                    'break_minutes' => $t->break_minutes, 'notes' => 'Open shift: needs someone', 'status' => $d < 4 ? 'published' : 'draft', 'created_by' => $owner]);
            }
        });

        $c->step('waiter teams', function () use ($c, $site) {
            if (! $c->has('waiter_teams') || $c->count('waiter_teams') > 0) {
                return;
            }
            $emps = DB::table('employees')->orderBy('id')->limit(8)->pluck('id')->all();
            foreach (['Team Sunrise' => array_slice($emps, 0, 4), 'Team Sunset' => array_slice($emps, 4, 4)] as $name => $members) {
                if (! $members) {
                    continue;
                }
                $tid = $c->ins('waiter_teams', ['site_id' => $site, 'name' => $name, 'is_active' => true]);
                foreach ($members as $e) {
                    $c->once('waiter_team_members', ['employee_id' => $e], ['team_id' => $tid]);
                }
            }
        });

        $c->step('upsell rules', function () use ($c) {
            if (DB::table('config_entries')->where('entity', 'upsell')->exists()) {
                return;
            }
            $have = DB::table('config_entries')->where('entity', 'item')->pluck('code')->all();
            $rules = [
                ['Burger and a drink', 'Would the guest like a drink with the burger?', ['CLASSIC-BURGER'], ['CRAFT-ALE', 'ROSE-TEA', 'BARLEY-COFFEE'], []],
                ['Pizza and a side', 'Offer coleslaw or flatbread with the pizza.', ['MARGHERITA-PIZZA', 'PEPPERONI-PIZZA', 'BBQ-PIZZA', 'FOUR-CHEESE-PIZZA'], ['COLESLAW', 'CHARRED-FLATBREAD'], []],
                ['Dessert after a main', 'Suggest dessert: lemon cake or a berry tart.', ['HERB-ROASTED-RIBS', 'GRILLED-CHOPS', 'WOOD-FIRED-CHICKEN'], ['LEMON-CAKE', 'BERRY-TART'], ['FRI', 'SAT', 'SUN']],
            ];
            foreach ($rules as $n => [$name, $msg, $trig, $sugg, $days]) {
                $trig = array_values(array_intersect($trig, $have));
                $sugg = array_values(array_intersect($sugg, $have));
                if (! $trig || ! $sugg) {
                    continue;
                }
                $c->ins('config_entries', ['entity' => 'upsell', 'code' => 'UPS-'.str_pad((string) ($n + 1), 5, '0', STR_PAD_LEFT), 'name' => $name, 'is_active' => true,
                    'data' => ['message' => $msg, 'trigger_items' => $trig, 'suggest_items' => $sugg, 'weekdays' => $days, 'position' => $n]]);
            }
        });

        $c->step('purchase process documents', function () use ($c, $owner, $site) {
            if (! $c->has('purchase_orders') || DB::table('purchase_orders')->where('number', 'like', 'PO-OPS-%')->exists()) {
                return;
            }
            $suppliers = $c->ids('suppliers', 6);
            $items = DB::table('stock_items')->orderBy('id')->limit(12)->get(['id'])->all();
            if (! $suppliers || count($items) < 3) {
                return;
            }
            $po = function (string $status, int $n, int $daysAgo) use ($c, $owner, $site, $suppliers, $items) {
                $id = $c->ins('purchase_orders', ['number' => 'PO-OPS-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'site_id' => $site, 'supplier_id' => $suppliers[$n % count($suppliers)], 'status' => $status,
                    'expected_date' => Carbon::now()->subDays($daysAgo - 4)->toDateString(), 'notes' => 'Demo order', 'created_by' => $owner, 'approved_by' => in_array($status, ['draft', 'submitted'], true) ? null : $owner,
                    'approved_at' => in_array($status, ['draft', 'submitted'], true) ? null : Carbon::now()->subDays($daysAgo), 'created_at' => Carbon::now()->subDays($daysAgo), 'updated_at' => Carbon::now()->subDays($daysAgo)]);
                $lines = [];
                foreach (array_slice($items, $n % 4, 3) as $it) {
                    $qty = 10 + $n * 3;
                    $recv = in_array($status, ['received', 'closed'], true) ? $qty : ($status === 'partially_received' ? intdiv($qty, 2) : 0);
                    $cost = 400 + ($it->id % 9) * 150;
                    $lid = $c->ins('purchase_order_lines', ['purchase_order_id' => $id, 'stock_item_id' => $it->id, 'qty' => $qty, 'received_qty' => $recv, 'unit_cost_cents' => $cost]);
                    $lines[] = [$lid, $qty, $cost];
                }

                return [$id, $lines];
            };
            $n = 0;
            foreach (['draft', 'draft', 'submitted', 'submitted', 'approved', 'approved', 'approved', 'partially_received', 'partially_received'] as $st) {
                $po($st, ++$n, 3 + $n);
            }
            // Received orders with invoices at each stage: entered, disputed, approved and due, approved and overdue.
            $stages = [['entered', 2, 20], ['entered', 5, 25], ['disputed', 8, 30], ['approved', 15, 40], ['approved', -10, 45], ['approved', -25, 60]];
            foreach ($stages as $k => [$st, $dueIn, $ago]) {
                [$id, $lines] = $po('received', ++$n, $ago);
                $sum = array_sum(array_map(fn ($l) => (int) round($l[1] * $l[2]), $lines));
                $inv = $c->ins('supplier_invoices', ['supplier_id' => DB::table('purchase_orders')->where('id', $id)->value('supplier_id'), 'purchase_order_id' => $id, 'site_id' => $site, 'invoice_no' => 'OPS-INV-'.(500 + $k),
                    'invoice_date' => Carbon::now()->subDays($ago - 2)->toDateString(), 'due_date' => Carbon::now()->addDays($dueIn)->toDateString(), 'stated_total_cents' => $st === 'disputed' ? (int) ($sum * 1.07) : $sum,
                    'lines_total_cents' => $sum, 'status' => $st, 'exceptions' => $st === 'disputed' ? ['The invoice total is 7% above the lines received.'] : null, 'status_reason' => $st === 'disputed' ? 'Price differs from the order' : null,
                    'entered_by' => $owner, 'approved_by' => $st === 'approved' ? $owner : null, 'approved_at' => $st === 'approved' ? Carbon::now()->subDays($ago - 5) : null]);
                foreach ($lines as [$lid, $qty, $cost]) {
                    $c->ins('supplier_invoice_lines', ['supplier_invoice_id' => $inv, 'purchase_order_line_id' => $lid, 'qty' => $qty, 'unit_cost_cents' => $cost]);
                }
            }
        });
    }
}
