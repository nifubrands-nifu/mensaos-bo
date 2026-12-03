<?php

namespace Database\Seeders;

use App\Models\Setting;
use App\Services\Reports\DemoSalesService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * A complete set of HISTORICAL demo data for every module: two sites, sales (through the same Ingestor the tills use), inventory,
 * purchasing, HR and payroll, finance, customers and banqueting. Nothing here is a live order, shift or open document that a till
 * would be waiting on.
 *
 *   php artisan db:seed --class=DemoDataSeeder      (or: php artisan demo:seed)
 *
 * Safe to run twice: a marker setting stops a second run (use `php artisan demo:seed --force` to add again is NOT offered; wipe the
 * database instead). Every insert drops columns the table does not have, so a schema change cannot crash the seeder.
 */
class DemoDataSeeder extends Seeder
{
    private array $cols = [];

    public function run(): void
    {
        if (Setting::get('demo_data_seeded')) {
            // An install seeded before the access, delivery and storage modules existed still gets their demo data, once.
            $this->extrasOnce();
            $this->deep();
            $this->command?->warn('Demo data was already loaded. Only the newer modules were topped up (if they had not been).');

            return;
        }
        mt_srand(2027);
        $now = now();
        // Everything except sales is one transaction: if any step fails nothing is left half-loaded, so running it again starts clean.
        if (! Setting::get('demo_base_seeded')) {
            \Illuminate\Support\Facades\DB::transaction(function () {
                $user = $this->owner();
                $sites = $this->sites();
                $this->command?->info('Sites ready.');
                $this->hr($user);
                $this->command?->info('HR and payroll ready.');
                $stock = $this->inventory($sites, $user);
                $this->command?->info('Inventory ready.');
                $this->purchasing($sites, $stock, $user);
                $this->command?->info('Purchasing ready.');
                $this->finance($sites, $user);
                $this->command?->info('Finance ready.');
                $this->customers($user);
                $this->banqueting($sites, $user);
                $this->command?->info('CRM and banqueting ready.');
                Setting::put('demo_base_seeded', now()->toDateTimeString());
            });
        }
        $sites = $this->sites();
        // Sales last: they run through the Ingestor and attendance needs the employees above.
        $svc = app(DemoSalesService::class);
        foreach ($sites as $i => $s) {
            $n = $svc->run(\App\Models\Site::find($s['id']), $i + 1, 60);
            $this->command?->info("{$s['code']}: {$n['orders']} orders, {$n['voids']} voids over 60 days.");
        }
        $this->extrasOnce();
        $this->deep();
        Setting::put('demo_data_seeded', $now->toDateTimeString());
        $this->command?->info('Demo data loaded. Sign in as the owner and open any module.');
    }


    /** Recipes, production, stock movements, till activity, finance and assets, HR and CRM (each section once, each isolated). */
    private function deep(): void
    {
        try {
            $s = new \Database\Seeders\Deep\DeepDemoSeeder;
            $this->command && $s->setCommand($this->command);
            $s->run();
        } catch (\Throwable $e) {
            $this->command?->warn('Deep demo data stopped: '.$e->getMessage());
        }
    }

    // ------------------------------------------------------------------ newer modules

    private function extrasOnce(): void
    {
        if (Setting::get('demo_extras_seeded')) {
            return;
        }
        mt_srand(2028);
        DB::transaction(function () {
            $owner = \App\Models\User::find($this->owner());
            $this->extras($owner);
            Setting::put('demo_extras_seeded', now()->toDateTimeString());
        });
        $this->command?->info('Access control, delivery and storage control demo data ready.');
    }

    /** Access control (designations, extra roles, a timed override, a review, policies), delivery configuration and shelf-life dishes. */
    private function extras(\App\Models\User $owner): void
    {
        $this->accessDemo($owner);
        $this->deliveryDemo($owner);
        $this->shelfDemo($owner);
    }

    private function demoUser(string $name, string $email, string $role): \App\Models\User
    {
        $id = DB::table('users')->where('email', $email)->value('id') ?: $this->ins('users', ['name' => $name, 'email' => $email, 'password' => Hash::make(bin2hex(random_bytes(8))), 'role' => $role,
            'all_sites' => false, 'is_active' => true, 'bo_access' => true]);
        foreach (DB::table('sites')->whereIn('code', ['WL', 'KR'])->pluck('id') as $sid) {
            DB::table('site_user')->where('site_id', $sid)->where('user_id', $id)->exists() || DB::table('site_user')->insert(['site_id' => $sid, 'user_id' => $id]);
        }

        return \App\Models\User::find($id);
    }

    private function accessDemo(\App\Models\User $owner): void
    {
        $A = \App\Services\Access\AccessAdmin::class;
        $mgr = $this->demoUser('Wanjiru Kamau (demo manager)', 'manager.demo@example.com', 'manager');
        $acc = $this->demoUser('Peter Otieno (demo accountant)', 'accountant.demo@example.com', 'accountant');
        $sto = $this->demoUser('Grace Achieng (demo storekeeper)', 'store.demo@example.com', 'storekeeper');
        $via = $this->demoUser('Samuel Mwangi (demo viewer)', 'viewer.demo@example.com', 'viewer');

        $grants = fn (array $codes) => collect($codes)->mapWithKeys(fn ($c) => [$c => ['effect' => 'allow', 'conditions' => null]])->all();
        $sup = \App\Models\Designation::where('code', 'kitchen_supervisor')->first() ?: $A::createDesignation($owner, 'Kitchen supervisor', 'kitchen_supervisor', 'Runs the kitchen day to day: stock requests, batches and the staff roster.');
        $A::saveDesignation($owner, $sup, $sup->name, $sup->description, $grants(['sites.view', 'stock.requisition', 'stock.batch', 'stock.receive', 'shifts.view', 'tasks.manage', 'hr.view']), $sup->version, 'Demo set-up');
        $sm = \App\Models\Designation::where('code', 'shift_manager')->first() ?: $A::createDesignation($owner, 'Shift manager', 'shift_manager', 'Covers the floor: sales, shifts and bookings, on trading days only.');
        $g = $grants(['sites.view', 'sales.view', 'shifts.view', 'shifts.verify', 'bookings.view', 'bookings.manage']);
        $g['sales.export'] = ['effect' => 'allow', 'conditions' => ['days' => [1, 2, 3, 4, 5, 6, 7], 'from' => '06:00', 'to' => '23:30']];
        $g['sales.reprocess'] = ['effect' => 'deny', 'conditions' => null];
        $A::saveDesignation($owner, $sm, $sm->name, $sm->description, $g, $sm->version, 'Demo set-up');

        $site = (int) DB::table('sites')->where('code', 'WL')->value('id');
        $A::setUserDesignations($owner, $mgr, [['designation_id' => $sm->id, 'valid_from' => now()->subDays(20)->toDateString(), 'valid_to' => null, 'site_ids' => [$site], 'reason' => null]], 'Covers the Westlands floor');
        $A::setUserDesignations($owner, $sto, [['designation_id' => $sup->id, 'valid_from' => now()->subDays(5)->toDateString(), 'valid_to' => now()->addDays(25)->toDateString(), 'site_ids' => null, 'reason' => null]], 'Acting kitchen supervisor while the supervisor is on leave');
        // A timed personal permission, and a critical one that waits for a second person.
        try {
            $A::setOverride($owner, $via, 'sales.export', 'allow', 'Month-end export for the owner', now()->addDays(7)->toDateTimeString(), [$site], null);
            $A::setOverride($owner, $acc, 'stock.adjust', 'allow', 'Stock count variances at month end', now()->addDays(10)->toDateTimeString(), null, null);
        } catch (\Throwable $e) {
            $this->command?->warn('Access override demo skipped: '.$e->getMessage());
        }
        try {
            $A::savePolicies($owner, [], ['customers.erase'], 30, true, 'Demo policy: erasing customers stays with the owner, overrides last 30 days at most');
        } catch (\Throwable $e) {
            $this->command?->warn('Access policy demo skipped: '.$e->getMessage());
        }
        // One closed review (everyone kept) and one open review with a few decisions still to take.
        if (! \App\Models\AccessReview::where('name', 'like', 'Demo%')->exists()) {
            $r1 = $A::startReview($owner, 'Demo: Q3 access review');
            foreach ($r1->items as $it) {
                $A::decideItem($owner, $it, 'keep', 'Role still matches the job');
            }
            $A::closeReview($owner, $r1);
            DB::table('access_reviews')->where('id', $r1->id)->update(['created_at' => now()->subDays(45), 'closed_at' => now()->subDays(44)]);
            $r2 = $A::startReview($owner, 'Demo: Q4 access review');
            foreach ($r2->items->take(3) as $it) {
                $A::decideItem($owner, $it, 'keep', null);
            }
        }
    }

    private function cfg(\App\Models\User $owner, string $entity, array $in): void
    {
        if (\App\Models\ConfigEntry::where('entity', $entity)->whereIn('code', [$in['code'], strtoupper($in['code'])])->exists()) {
            return;
        }
        app(\App\Services\ConfigService::class)->save($owner, $entity, null, $in);
    }

    private function deliveryDemo(\App\Models\User $owner): void
    {
        $this->cfg($owner, 'delivery_zone', ['code' => 'NEAR', 'name' => 'Near zone (Westlands, Parklands)', 'areas' => 'Westlands, Parklands, Kangemi', 'fee' => 150, 'free_over' => 3500, 'min_order' => 500, 'lead_minutes' => 20]);
        $this->cfg($owner, 'delivery_zone', ['code' => 'MID', 'name' => 'Mid zone (Kilimani, Lavington, Karen)', 'areas' => 'Kilimani, Lavington, Karen, Hurlingham', 'fee' => 300, 'free_over' => 5000, 'min_order' => 800, 'lead_minutes' => 30, 'peak_from' => '18:00', 'peak_to' => '21:00', 'peak_extra' => 100]);
        $this->cfg($owner, 'delivery_zone', ['code' => 'FAR', 'name' => 'Far zone (CBD, South C)', 'areas' => 'CBD, South C, Upper Hill, Langata', 'fee' => 450, 'min_order' => 1200, 'lead_minutes' => 45, 'peak_from' => '18:00', 'peak_to' => '21:00', 'peak_extra' => 150]);
        $this->cfg($owner, 'delivery_setting', ['code' => 'MAIN', 'name' => 'Delivery rules', 'prep_mode' => 'auto', 'default_lead_minutes' => 30, 'default_promise_minutes' => 45, 'packing_enabled' => '1', 'payment_policy' => 'on_return',
            'guest_policy' => 'pickup_only', 'out_of_area' => 'block', 'require_shift' => '1', 'driver_max_open' => 3, 'return_minutes' => 40, 'require_proof' => '1', 'close_while_out' => '0',
            'fee_item_code' => '', 'workload_minutes' => 15, 'show_workload' => '1', 'late_return_alert' => 20]);
        foreach ([['NOANSWER', 'Customer did not answer', 'cancel', false], ['WRONGADDR', 'Wrong or unreachable address', 'cancel', false], ['CHANGEDMIND', 'Customer changed their mind', 'cancel', true], ['LATE', 'Delivery too late, customer refused', 'cancel', true],
            ['EXPIRED', 'Food expired while waiting', 'writeoff', false], ['STAFFMEAL', 'Given to staff', 'writeoff', true], ['SPOILT', 'Spilt or damaged in transit', 'writeoff', true]] as [$c, $n, $k, $rc]) {
            $this->cfg($owner, 'delivery_reason', ['code' => $c, 'name' => $n, 'kind' => $k, 'requires_comment' => $rc ? '1' : '0']);
        }
    }

    private function shelfDemo(\App\Models\User $owner): void
    {
        // The code is the item SKU, built the same way the demo sales build it, so the POS finds these dishes on its menu.
        $sku = fn (string $name) => strtoupper(substr(md5($name), 0, 6));
        foreach ([['Samosas', 'Samosa', 180, 1], ['Soup of the Day', 'Soup', 240, 2], ['Pasta Alfredo', 'Alfredo', 120, 3], ['Cheesecake', 'Cake', 480, 4], ['Grilled Chicken', 'Chicken', 90, 5]] as [$n, $short, $mins, $pos]) {
            $this->cfg($owner, 'shelf_item', ['code' => $sku($n), 'name' => $n, 'short_name' => $short, 'shelf_life_minutes' => $mins, 'position' => $pos]);
        }
        $this->cfg($owner, 'shelf_setting', ['code' => 'MAIN', 'name' => 'Storage control rules', 'columns' => 3, 'writeoff_account' => 'Food waste', 'show_stock_to_cashier' => '1', 'edit_window_minutes' => 10, 'risky_after_minutes' => 5]);
    }

    // ------------------------------------------------------------------ helpers

    /** Insert one row, keeping only columns the table has, and stamping created_at/updated_at when it has them. */
    private function ins(string $table, array $row): int
    {
        $cols = $this->cols[$table] ??= Schema::getColumnListing($table);
        $now = now();
        foreach (['created_at', 'updated_at'] as $c) {
            if (in_array($c, $cols, true) && ! array_key_exists($c, $row)) {
                $row[$c] = $now;
            }
        }
        foreach ($row as $k => $v) {
            if (is_array($v)) {
                $row[$k] = json_encode($v);
            }
        }

        return (int) DB::table($table)->insertGetId(array_intersect_key($row, array_flip($cols)));
    }

    private function owner(): int
    {
        $id = DB::table('users')->orderBy('id')->value('id');
        if ($id) {
            return (int) $id;
        }

        return $this->ins('users', ['name' => 'Demo Owner', 'email' => 'owner@example.com', 'password' => Hash::make(bin2hex(random_bytes(8))), 'role' => 'owner', 'all_sites' => true, 'is_active' => true]);
    }

    /** @return list<array{id:int,code:string,name:string,storages:array<string,int>}> */
    private function sites(): array
    {
        $out = [];
        foreach ([['WL', 'MensaOS Restaurant, Westlands'], ['KR', 'MensaOS Bar & Grill, Karen']] as [$code, $name]) {
            $id = DB::table('sites')->where('code', $code)->value('id') ?: $this->ins('sites', ['code' => $code, 'name' => $name, 'timezone' => 'Africa/Nairobi', 'currency' => 'KES', 'is_active' => true, 'last_seen_at' => now()->subMinutes(3)]);
            DB::table('terminals')->where('site_id', $id)->where('code', $code.'-T1')->exists() || $this->ins('terminals', ['site_id' => $id, 'code' => $code.'-T1', 'last_seen_at' => now()->subMinutes(3), 'app_version' => '1.0.0']);
            DB::table('terminals')->where('site_id', $id)->where('code', $code.'-T2')->exists() || $this->ins('terminals', ['site_id' => $id, 'code' => $code.'-T2', 'last_seen_at' => now()->subMinutes(5), 'app_version' => '1.0.0']);
            $st = [];
            foreach ([['MAIN', 'Main store', 'store', 'cost', true], ['KIT', 'Kitchen', 'kitchen', 'revenue', false], ['BAR', 'Bar', 'bar', 'revenue', false]] as [$c, $n, $k, $p, $d]) {
                $st[$c] = (int) (DB::table('storages')->where('site_id', $id)->where('code', $c)->value('id') ?: $this->ins('storages', ['site_id' => $id, 'code' => $c, 'name' => $n, 'kind' => $k, 'purpose' => $p, 'is_default' => $d, 'is_active' => true]));
            }
            $out[] = ['id' => (int) $id, 'code' => $code, 'name' => $name, 'storages' => $st];
        }
        foreach (DB::table('users')->pluck('id') as $uid) {
            foreach ($out as $s) {
                if (! DB::table('site_user')->where('site_id', $s['id'])->where('user_id', $uid)->exists()) {
                    DB::table('site_user')->insert(['site_id' => $s['id'], 'user_id' => $uid]);
                }
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ HR

    private function hr(int $user): array
    {
        $dep = [];
        foreach (['Kitchen', 'Service', 'Bar', 'Management', 'Stores'] as $i => $n) {
            $dep[$n] = DB::table('departments')->where('name', $n)->value('id') ?: $this->ins('departments', ['name' => $n, 'code' => (string) (10 + $i), 'is_active' => true]);
        }
        $jt = [];
        foreach (['Head Chef', 'Cook', 'Waiter', 'Bartender', 'Manager', 'Storekeeper', 'Cashier'] as $n) {
            $jt[$n] = DB::table('job_titles')->where('name', $n)->value('id') ?: $this->ins('job_titles', ['name' => $n, 'is_active' => true]);
        }
        $people = [
            ['James', 'Mwangi', 'Service', 'Waiter', 38000], ['Lily', 'Wanjiru', 'Service', 'Waiter', 38000], ['Kerry', 'Achieng', 'Service', 'Cashier', 42000],
            ['Eugene', 'Otieno', 'Service', 'Waiter', 36000], ['Amina', 'Hassan', 'Service', 'Waiter', 36000], ['Peter', 'Kamau', 'Kitchen', 'Head Chef', 95000],
            ['Grace', 'Njeri', 'Kitchen', 'Cook', 52000], ['Musa', 'Omondi', 'Kitchen', 'Cook', 48000], ['Brian', 'Kiptoo', 'Bar', 'Bartender', 45000],
            ['Faith', 'Chebet', 'Bar', 'Bartender', 45000], ['Daniel', 'Maina', 'Management', 'Manager', 150000], ['Joyce', 'Atieno', 'Stores', 'Storekeeper', 40000],
        ];
        $emp = [];
        foreach ($people as $i => [$f, $l, $d, $t, $pay]) {
            $no = sprintf('E%03d', $i + 1);
            $id = DB::table('employees')->where('number', $no)->value('id') ?: $this->ins('employees', [
                'number' => $no, 'first_name' => $f, 'last_name' => $l, 'display_name' => $f, 'email' => strtolower($f).'@demo.example', 'phone' => '0712'.str_pad((string) (345600 + $i), 6, '0'),
                'job_title_id' => $jt[$t], 'department_id' => $dep[$d], 'start_date' => now()->subMonths(6 + $i * 2)->toDateString(), 'status' => 'active',
            ]);
            $this->ins('employee_pay_profiles', ['employee_id' => $id, 'effective_from' => now()->subMonths(8)->startOfMonth()->toDateString(), 'pay_type' => 'monthly', 'base_cents' => $pay * 100, 'currency' => 'KES', 'created_by' => $user]);
            $emp[] = ['id' => (int) $id, 'gross' => $pay * 100, 'number' => $no];
        }
        if (DB::table('leave_types')->count() === 0) {
            $this->ins('leave_types', ['code' => 'ANNUAL', 'name' => 'Annual leave', 'is_paid' => true, 'annual_days' => 21]);
            $this->ins('leave_types', ['code' => 'SICK', 'name' => 'Sick leave', 'is_paid' => true, 'annual_days' => 14]);
        }
        // Three finished, paid payroll runs (demo figures: simplified statutory rates, not a tax computation).
        for ($m = 3; $m >= 1; $m--) {
            $start = now()->subMonths($m)->startOfMonth();
            $end = $start->copy()->endOfMonth();
            $run = $this->ins('payroll_runs', ['number' => 'PR-'.$start->format('Ym'), 'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(), 'currency' => 'KES', 'status' => 'paid',
                'payslip_count' => count($emp), 'created_by' => $user, 'calculated_by' => $user, 'approved_by' => $user, 'paid_by' => $user, 'calculated_at' => $end, 'approved_at' => $end, 'paid_at' => $end->copy()->addDay()]);
            $g = $n = $ec = 0;
            foreach ($emp as $k => $e) {
                $gross = $e['gross'];
                $nssf = (int) round(min($gross, 7_200_000) * 0.06);
                $shif = (int) round($gross * 0.0275);
                $house = (int) round($gross * 0.015);
                $paye = max(0, (int) round(($gross - $nssf - $shif - $house - 240_000) * 0.2));
                $net = $gross - $nssf - $shif - $house - $paye;
                $this->ins('payslips', ['payroll_run_id' => $run, 'employee_id' => $e['id'], 'number' => 'PS-'.$start->format('Ym').'-'.($k + 1), 'gross_cents' => $gross, 'taxable_cents' => $gross, 'taxable_after_cents' => $gross - $nssf - $shif - $house,
                    'paye_cents' => $paye, 'nssf_employee_cents' => $nssf, 'nssf_employer_cents' => $nssf, 'shif_cents' => $shif, 'housing_employee_cents' => $house, 'housing_employer_cents' => $house, 'net_cents' => $net,
                    'lines' => [['label' => 'Basic pay', 'amount_cents' => $gross]], 'snapshot' => ['demo' => true], 'email_status' => 'sent', 'emailed_at' => $end]);
                $g += $gross;
                $n += $net;
                $ec += $gross + $nssf + $house;
            }
            DB::table('payroll_runs')->where('id', $run)->update(['gross_cents' => $g, 'net_cents' => $n, 'employer_cost_cents' => $ec]);
        }

        return $emp;
    }

    // ------------------------------------------------------------------ inventory

    /** @return array{items: list<array{id:int,unit:string,cost:int}>} */
    private function inventory(array $sites, int $user): array
    {
        $grp = [];
        foreach (['Meat & Fish' => 'MEAT', 'Produce' => 'PROD', 'Dairy & Eggs' => 'DAIRY', 'Dry goods' => 'DRY', 'Beverages' => 'BEV', 'Spirits & Wine' => 'SPIRIT'] as $n => $gc) {
            $i = count($grp);
            $grp[$n] = DB::table('stock_groups')->where('name', $n)->value('id') ?: $this->ins('stock_groups', ['code' => $gc, 'name' => $n, 'position' => $i, 'is_active' => true]);
        }
        $defs = [
            ['BEEF', 'Beef (rump)', 'kg', 'Meat & Fish', 78000, 25], ['CHKN', 'Chicken (whole)', 'kg', 'Meat & Fish', 42000, 30], ['FISH', 'Tilapia fillet', 'kg', 'Meat & Fish', 68000, 15],
            ['TOMA', 'Tomatoes', 'kg', 'Produce', 9000, 20], ['ONIO', 'Onions', 'kg', 'Produce', 8000, 20], ['POTA', 'Potatoes', 'kg', 'Produce', 7000, 40], ['LETT', 'Lettuce', 'each', 'Produce', 6000, 15],
            ['MILK', 'Milk', 'l', 'Dairy & Eggs', 7500, 30], ['CHSE', 'Mozzarella', 'kg', 'Dairy & Eggs', 120000, 8], ['EGGS', 'Eggs (tray)', 'each', 'Dairy & Eggs', 55000, 10],
            ['RICE', 'Rice', 'kg', 'Dry goods', 18000, 50], ['FLOU', 'Wheat flour', 'kg', 'Dry goods', 12000, 40], ['OIL', 'Cooking oil', 'l', 'Dry goods', 32000, 30], ['COFE', 'Coffee beans', 'kg', 'Dry goods', 140000, 6],
            ['SODA', 'Soda (crate)', 'each', 'Beverages', 95000, 12], ['JUIC', 'Juice concentrate', 'l', 'Beverages', 38000, 10], ['TUSK', 'Tusker lager (crate)', 'each', 'Beverages', 310000, 10],
            ['WINE', 'House wine', 'each', 'Spirits & Wine', 85000, 24], ['GIN', 'Gin (bottle)', 'each', 'Spirits & Wine', 280000, 8],
        ];
        $items = [];
        foreach ($defs as [$code, $name, $unit, $g, $cost, $reorder]) {
            $id = DB::table('stock_items')->where('code', $code)->value('id') ?: $this->ins('stock_items', ['code' => $code, 'name' => $name, 'unit' => $unit, 'reorder_level' => $reorder, 'is_active' => true,
                'item_type' => 'product', 'stock_group_id' => $grp[$g], 'estimated_cost_cents' => $cost]);
            $items[] = ['id' => (int) $id, 'unit' => $unit, 'cost' => $cost, 'reorder' => $reorder, 'bar' => in_array($g, ['Beverages', 'Spirits & Wine'], true)];
        }
        // Opening stock 60 days ago, then a weekly drift of waste and small adjustments. Balances are written to match the ledger.
        foreach ($sites as $s) {
            $bal = [];
            foreach ($items as $it) {
                $sid = $it['bar'] ? $s['storages']['BAR'] : $s['storages']['KIT'];
                $q = $it['reorder'] * mt_rand(14, 30) / 10;
                $this->ins('stock_ledger', ['site_id' => $s['id'], 'storage_id' => $sid, 'stock_item_id' => $it['id'], 'qty' => $q, 'unit_cost_cents' => $it['cost'], 'type' => 'adjustment', 'reason' => 'Opening stock', 'user_id' => $user, 'created_at' => now()->subDays(60)]);
                $bal[$it['id']] = [$sid, $q];
            }
            for ($d = 56; $d >= 1; $d -= 2) {
                foreach (array_rand($items, 3) as $k) {
                    $it = $items[$k];
                    $sid = $it['bar'] ? $s['storages']['BAR'] : $s['storages']['KIT'];
                    $q = round($it['reorder'] * mt_rand(2, 9) / 100, 3);
                    $this->ins('stock_ledger', ['site_id' => $s['id'], 'storage_id' => $sid, 'stock_item_id' => $it['id'], 'qty' => -$q, 'unit_cost_cents' => $it['cost'], 'type' => 'waste',
                        'reason' => ['Spoiled', 'Dropped', 'Expired', 'Over-prepared'][mt_rand(0, 3)], 'user_id' => $user, 'created_at' => now()->subDays($d)->setTime(mt_rand(9, 20), 0)]);
                    $bal[$it['id']][1] -= $q;
                }
            }
            foreach ($items as $it) {
                [$sid, $q] = $bal[$it['id']];
                $this->ins('stock_balances', ['storage_id' => $sid, 'stock_item_id' => $it['id'], 'qty' => max(0, round($q, 3)), 'avg_cost' => $it['cost'], 'last_cost_cents' => $it['cost'], 'updated_at' => now()]);
            }
        }

        return ['items' => $items];
    }

    // ------------------------------------------------------------------ purchasing

    private function purchasing(array $sites, array $stock, int $user): void
    {
        $sup = [];
        foreach ([['Kenchic Distributors', 14], ['Fresh Farms Produce', 7], ['Brookside Dairy', 14], ['Bidco Wholesale', 30], ['EABL Distributors', 30], ['City Butchery', 7]] as $i => [$n, $terms]) {
            $sup[] = (int) (DB::table('suppliers')->where('name', $n)->value('id') ?: $this->ins('suppliers', ['name' => $n, 'contact' => 'Sales desk', 'email' => 'orders'.$i.'@supplier.example', 'phone' => '0720'.str_pad((string) (100100 + $i), 6, '0'), 'payment_terms_days' => $terms, 'is_active' => true]));
        }
        $items = $stock['items'];
        $po = 0;
        foreach ($sites as $s) {
            for ($w = 8; $w >= 0; $w--) {
                $date = now()->subWeeks($w)->subDays(mt_rand(0, 3))->setTime(9, 0);
                $status = $w >= 3 ? 'received' : ($w === 2 ? 'partially_received' : ($w === 1 ? 'approved' : 'submitted'));
                $sid = $sup[($po++) % count($sup)];
                $order = $this->ins('purchase_orders', ['number' => 'PO-'.$s['code'].'-'.str_pad((string) $po, 6, '0', STR_PAD_LEFT), 'site_id' => $s['id'], 'supplier_id' => $sid, 'status' => $status, 'expected_date' => $date->copy()->addDays(2)->toDateString(), 'notes' => 'Weekly order (demo)',
                    'created_by' => $user, 'approved_by' => $status === 'submitted' ? null : $user, 'approved_at' => $status === 'submitted' ? null : $date, 'created_at' => $date, 'updated_at' => $date]);
                $lines = [];
                foreach (array_rand($items, 4) as $k) {
                    $it = $items[$k];
                    $qty = max(1, round($it['reorder'] * mt_rand(5, 15) / 10, 1));
                    $recv = $status === 'received' ? $qty : ($status === 'partially_received' ? round($qty / 2, 1) : 0);
                    $cost = (int) round($it['cost'] * mt_rand(95, 108) / 100);
                    $lid = $this->ins('purchase_order_lines', ['purchase_order_id' => $order, 'stock_item_id' => $it['id'], 'qty' => $qty, 'received_qty' => $recv, 'unit_cost_cents' => $cost]);
                    $lines[] = [$lid, $it, $qty, $recv, $cost];
                }
                if ($status === 'received' || $status === 'partially_received') {
                    $gr = $this->ins('goods_receipts', ['purchase_order_id' => $order, 'site_id' => $s['id'], 'request_key' => 'demo-gr-'.$order, 'reference' => 'DN-'.(1000 + $po), 'received_by' => $user, 'created_at' => $date->copy()->addDays(2)]);
                    foreach ($lines as [$lid, $it, $qty, $recv, $cost]) {
                        if ($recv <= 0) {
                            continue;
                        }
                        $this->ins('goods_receipt_lines', ['goods_receipt_id' => $gr, 'purchase_order_line_id' => $lid, 'stock_item_id' => $it['id'], 'qty' => $recv, 'unit_cost_cents' => $cost]);
                        $store = $s['storages']['MAIN'];
                        $this->ins('stock_ledger', ['site_id' => $s['id'], 'storage_id' => $store, 'stock_item_id' => $it['id'], 'qty' => $recv, 'unit_cost_cents' => $cost, 'type' => 'receipt', 'ref_type' => 'goods_receipt', 'ref_id' => $gr, 'user_id' => $user, 'created_at' => $date->copy()->addDays(2)]);
                        $row = DB::table('stock_balances')->where('storage_id', $store)->where('stock_item_id', $it['id'])->first();
                        if ($row) {
                            $nq = $row->qty + $recv;
                            DB::table('stock_balances')->where('id', $row->id)->update(['qty' => $nq, 'avg_cost' => round(($row->qty * $row->avg_cost + $recv * $cost) / max($nq, 0.001), 4), 'last_cost_cents' => $cost]);
                        } else {
                            $this->ins('stock_balances', ['storage_id' => $store, 'stock_item_id' => $it['id'], 'qty' => $recv, 'avg_cost' => $cost, 'last_cost_cents' => $cost, 'updated_at' => now()]);
                        }
                    }
                    if ($status === 'received') {
                        $total = array_sum(array_map(fn ($l) => (int) round($l[3] * $l[4]), $lines));
                        $due = $date->copy()->addDays(2 + (int) DB::table('suppliers')->where('id', $sid)->value('payment_terms_days'));
                        $inv = $this->ins('supplier_invoices', ['supplier_id' => $sid, 'purchase_order_id' => $order, 'site_id' => $s['id'], 'invoice_no' => 'INV-'.$s['code'].'-'.(5000 + $po), 'invoice_date' => $date->copy()->addDays(2)->toDateString(),
                            'due_date' => $due->toDateString(), 'stated_total_cents' => $total, 'lines_total_cents' => $total, 'status' => 'approved', 'entered_by' => $user, 'approved_by' => $user, 'approved_at' => $date->copy()->addDays(3)]);
                        foreach ($lines as [$lid, $it, $qty, $recv, $cost]) {
                            $this->ins('supplier_invoice_lines', ['supplier_invoice_id' => $inv, 'purchase_order_line_id' => $lid, 'qty' => $recv, 'unit_cost_cents' => $cost]);
                        }
                    }
                }
            }
        }
    }

    // ------------------------------------------------------------------ finance

    private function finance(array $sites, int $user): void
    {
        $fa = [];
        foreach ([['Cash on hand, Westlands', 'cash', $sites[0]['id'], 4_500_000], ['Cash on hand, Karen', 'cash', $sites[1]['id'], 3_200_000], ['Equity Bank main', 'bank', null, 85_000_000], ['M-Pesa paybill', 'mobile', null, 12_400_000], ['Petty cash', 'petty', $sites[0]['id'], 500_000]] as [$n, $k, $site, $open]) {
            $id = DB::table('financial_accounts')->where('name', $n)->value('id') ?: $this->ins('financial_accounts', ['name' => $n, 'kind' => $k, 'currency' => 'KES', 'site_id' => $site, 'is_active' => true]);
            $this->ins('account_entries', ['financial_account_id' => $id, 'amount_cents' => $open, 'type' => 'opening', 'reason' => 'Opening balance', 'user_id' => $user, 'created_at' => now()->subDays(90)]);
            for ($d = 80; $d >= 1; $d -= 4) {
                $in = mt_rand(2, 9) * 100_000;
                $this->ins('account_entries', ['financial_account_id' => $id, 'amount_cents' => $in, 'type' => 'deposit', 'reference' => 'DEP-'.$id.'-'.$d, 'reason' => 'Takings banked', 'user_id' => $user, 'created_at' => now()->subDays($d)]);
                $this->ins('account_entries', ['financial_account_id' => $id, 'amount_cents' => -mt_rand(1, 6) * 100_000, 'type' => 'payment', 'reference' => 'PAY-'.$id.'-'.$d, 'reason' => 'Supplier and running costs', 'user_id' => $user, 'created_at' => now()->subDays($d - 1)]);
            }
            $fa[$n] = (int) $id;
        }
        $cat = [];
        foreach (['Utilities', 'Rent', 'Transport', 'Repairs & maintenance', 'Cleaning', 'Marketing', 'Licences'] as $n) {
            $cat[$n] = (int) (DB::table('expense_categories')->where('name', $n)->value('id') ?: $this->ins('expense_categories', ['name' => $n, 'is_active' => true]));
        }
        $rows = [['Utilities', 'Electricity token', 18500], ['Utilities', 'Water bill', 9200], ['Rent', 'Monthly rent', 320000], ['Transport', 'Delivery van fuel', 14500], ['Repairs & maintenance', 'Fridge compressor repair', 42000],
            ['Cleaning', 'Cleaning supplies', 8800], ['Marketing', 'Social media ads', 25000], ['Licences', 'County business permit', 60000]];
        foreach ($sites as $si => $s) {
            foreach ($rows as $i => [$c, $desc, $amt]) {
                $d = now()->subDays(3 + $i * 7 + $si * 2);
                $paid = $i < 6;
                $this->ins('expenses', ['number' => 'EXP-'.$s['code'].'-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT), 'site_id' => $s['id'], 'expense_category_id' => $cat[$c], 'claimant_id' => $user, 'description' => $desc,
                    'expense_date' => $d->toDateString(), 'amount_cents' => $amt * 100, 'currency' => 'KES', 'status' => $paid ? 'paid' : 'approved', 'financial_account_id' => $paid ? $fa['Equity Bank main'] : null,
                    'approved_by' => $user, 'paid_by' => $paid ? $user : null, 'paid_at' => $paid ? $d->copy()->addDay() : null, 'created_at' => $d]);
            }
        }

        $this->pettyAndBills($sites, $fa, $cat, $user);
    }

    /** Petty cash with a float and vouchers, a safe, and standing payments (rent, internet, water, electricity) with their bills. */
    private function pettyAndBills(array $sites, array $fa, array $cat, int $user): void
    {
        $petty = $fa['Petty cash'] ?? null;
        if ($petty) {
            DB::table('financial_accounts')->where('id', $petty)->update(['float_cents' => 5_000_000, 'custodian_id' => $user, 'notes' => 'Office drawer']);
            $voucherRows = [['Mama Safi', 'Cleaning', 'Mops and detergent', 3_450_00, 'paid'], ['Boda rider', 'Transport', 'Urgent delivery to the supplier', 1_200_00, 'paid'], ['Hardware Mart', 'Repairs & maintenance', 'Door hinges', 2_800_00, 'paid'],
                ['Kenya Power', 'Utilities', 'Token top-up', 5_000_00, 'approved'], ['Stationers Ltd', 'Marketing', 'Printing menus', 4_300_00, 'submitted'], ['Fresh Mart', 'Cleaning', 'Cleaning cloths', 900_00, 'draft']];
            foreach ($voucherRows as $i => [$payee, $c, $desc, $amt, $st]) {
                $d = now()->subDays(12 - $i * 2);
                $id = $this->ins('petty_vouchers', ['number' => 'PV-'.str_pad((string) (900 + $i), 6, '0', STR_PAD_LEFT), 'financial_account_id' => $petty, 'site_id' => $sites[0]['id'], 'payee' => $payee, 'expense_category_id' => $cat[$c], 'description' => $desc,
                    'voucher_date' => $d->toDateString(), 'amount_cents' => $amt, 'tax_cents' => 0, 'currency' => 'KES', 'status' => $st, 'receipt_ref' => 'RCT-'.(5000 + $i), 'requested_by' => $user,
                    'approved_by' => in_array($st, ['approved', 'paid']) ? $user : null, 'approved_at' => in_array($st, ['approved', 'paid']) ? $d : null, 'paid_by' => $st === 'paid' ? $user : null, 'paid_at' => $st === 'paid' ? $d : null, 'created_at' => $d]);
                if ($st === 'paid') {
                    $this->ins('account_entries', ['financial_account_id' => $petty, 'amount_cents' => -$amt, 'type' => 'voucher', 'ref_type' => 'petty_voucher', 'ref_id' => $id, 'reference' => 'PV-'.str_pad((string) (900 + $i), 6, '0', STR_PAD_LEFT), 'reason' => 'Voucher to '.$payee, 'user_id' => $user, 'created_at' => $d]);
                }
            }
        }
        $safe = DB::table('financial_accounts')->where('name', 'Safe, Westlands')->value('id') ?: $this->ins('financial_accounts', ['name' => 'Safe, Westlands', 'kind' => 'safe', 'currency' => 'KES', 'site_id' => $sites[0]['id'], 'is_active' => true, 'float_cents' => 20_000_000, 'notes' => 'Back office safe']);
        $this->ins('account_entries', ['financial_account_id' => $safe, 'amount_cents' => 18_500_000, 'type' => 'opening', 'reason' => 'Opening balance', 'user_id' => $user, 'created_at' => now()->subDays(60)]);

        $bank = $fa['Equity Bank main'] ?? null;
        $standing = [['Shop rent', 'Landlord Properties Ltd', 'Rent', 320_000_00, false, 'monthly', 5, 'cheque', 'LR-4471'], ['Fibre internet', 'Safaricom Business', 'Utilities', 12_500_00, false, 'monthly', 10, 'bank', 'ACC 7782201'],
            ['Water', 'Nairobi Water', 'Utilities', 9_000_00, true, 'monthly', 15, 'mobile', 'Paybill 444400 / 1029384'], ['Electricity', 'Kenya Power', 'Utilities', 45_000_00, true, 'monthly', 20, 'mobile', 'Paybill 888880 / 14400221'],
            ['Business permit', 'Nairobi County', 'Licences', 60_000_00, false, 'yearly', 28, 'bank', 'Permit 2290']];
        foreach ($standing as $i => [$name, $payee, $c, $amt, $var, $freq, $day, $method, $acc]) {
            $pid = DB::table('recurring_payments')->where('name', $name)->value('id') ?: $this->ins('recurring_payments', ['name' => $name, 'payee' => $payee, 'expense_category_id' => $cat[$c], 'site_id' => $sites[0]['id'], 'amount_cents' => $amt, 'is_variable' => $var,
                'currency' => 'KES', 'frequency' => $freq, 'due_day' => $day, 'starts_on' => now()->subMonths(3)->startOfMonth()->toDateString(), 'lead_days' => 10, 'method' => $method, 'financial_account_id' => $method === 'mobile' ? ($fa['M-Pesa paybill'] ?? $bank) : $bank,
                'payee_account' => $acc, 'is_active' => true, 'created_by' => $user]);
            if ($freq !== 'monthly') {
                continue;
            }
            for ($m = 3; $m >= 1; $m--) {   // the last three months, the older two already paid
                $due = now()->subMonthsNoOverflow($m)->startOfMonth()->day(min($day, 28));
                $paid = $m >= 2;
                $bid = $this->ins('recurring_bills', ['number' => 'RB-'.str_pad((string) (900 + $i * 10 + $m), 6, '0', STR_PAD_LEFT), 'recurring_payment_id' => $pid, 'due_date' => $due->toDateString(), 'amount_cents' => $var ? (int) ($amt * (0.8 + $m / 10)) : $amt, 'currency' => 'KES',
                    'status' => $paid ? 'paid' : 'due', 'method' => $method, 'financial_account_id' => $paid ? $bank : null, 'reference' => $paid ? 'REF'.(7000 + $i * 10 + $m) : null, 'paid_by' => $paid ? $user : null, 'paid_on' => $paid ? $due->toDateString() : null, 'created_at' => $due->copy()->subDays(10)]);
                if ($paid && $bank) {
                    $entry = $this->ins('account_entries', ['financial_account_id' => $bank, 'amount_cents' => -($var ? (int) ($amt * (0.8 + $m / 10)) : $amt), 'type' => 'bill_payment', 'ref_type' => 'recurring_bill', 'ref_id' => $bid, 'reference' => 'REF'.(7000 + $i * 10 + $m), 'reason' => $name, 'user_id' => $user, 'created_at' => $due]);
                    DB::table('recurring_bills')->where('id', $bid)->update(['entry_id' => $entry]);
                }
            }
        }
    }

    // ------------------------------------------------------------------ CRM

    private function customers(int $user): void
    {
        $names = ['Wanjiku Kariuki', 'Otieno Odhiambo', 'Fatuma Ali', 'Kevin Mutua', 'Sarah Njoroge', 'David Kimani', 'Mary Akinyi', 'Hassan Abdi', 'Esther Wambui', 'Collins Rotich', 'Lucy Muthoni', 'Samuel Ndungu', 'Ann Chepkoech', 'Victor Onyango', 'Rose Nyambura'];
        foreach ($names as $i => $n) {
            $created = now()->subDays(mt_rand(5, 160));
            $this->ins('customers', ['number' => sprintf('C%05d', $i + 1), 'type' => 'person', 'display_name' => $n, 'card_number' => '9000'.str_pad((string) ($i + 1), 6, '0', STR_PAD_LEFT), 'status' => 'active',
                'source' => ['staff', 'staff', 'online', 'pos'][mt_rand(0, 3)], 'created_by' => $user, 'last_activity_at' => now()->subDays(mt_rand(0, 40)), 'created_at' => $created, 'updated_at' => $created]);
        }
        foreach (['Safaricom PLC', 'Kenya Airways Staff Club'] as $i => $n) {
            $this->ins('customers', ['number' => sprintf('C%05d', 100 + $i), 'type' => 'company', 'display_name' => $n, 'legal_name' => $n.' Ltd', 'status' => 'active', 'source' => 'staff', 'created_by' => $user]);
        }
    }

    // ------------------------------------------------------------------ banqueting

    private function banqueting(array $sites, int $user): void
    {
        $custs = DB::table('customers')->orderBy('id')->limit(8)->pluck('id')->all();
        if (! $custs) {
            return;
        }
        $venue = [];
        foreach ($sites as $s) {
            $venue[$s['id']] = [
                $this->ins('venues', ['site_id' => $s['id'], 'name' => 'Garden Pavilion', 'kind' => 'room', 'seated_capacity' => 120, 'standing_capacity' => 180, 'is_active' => true]),
                $this->ins('venues', ['site_id' => $s['id'], 'name' => 'Boardroom', 'kind' => 'room', 'seated_capacity' => 20, 'standing_capacity' => 25, 'is_active' => true]),
            ];
        }
        $kinds = ['wedding', 'corporate', 'birthday', 'other'];
        $names = ['Njoroge Wedding Reception', 'Safaricom Team Dinner', 'Akinyi 30th Birthday', 'Annual Staff Party', 'Kimani Engagement', 'Product Launch Cocktail', 'Graduation Lunch', 'Charity Gala Dinner', 'Board Retreat Lunch', 'Baby Shower'];
        foreach ($names as $i => $n) {
            $s = $sites[$i % 2];
            $past = $i < 7;
            $start = ($past ? now()->subDays(8 + $i * 8) : now()->addDays(10 + $i * 5))->setTime(18, 0);
            $guests = mt_rand(30, 110);
            $ev = $this->ins('events', ['number' => 'EV-'.$start->format('Y').'-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT), 'site_id' => $s['id'], 'venue_id' => $venue[$s['id']][0], 'customer_id' => $custs[$i % count($custs)],
                'name' => $n, 'kind' => $kinds[$i % 4] === 'other' ? 'other' : $kinds[$i % 4], 'starts_at' => $start, 'ends_at' => $start->copy()->addHours(5), 'guests_expected' => $guests, 'guests_guaranteed' => $past ? $guests : null,
                'guests_final' => $past ? $guests - mt_rand(0, 6) : null, 'status' => $past ? 'completed' : 'confirmed', 'deposit_required_cents' => 5_000_000, 'created_by' => $user, 'confirmed_at' => $start->copy()->subDays(25), 'created_at' => $start->copy()->subDays(40)]);
            $this->ins('event_lines', ['event_id' => $ev, 'sort' => 1, 'kind' => 'menu', 'description' => 'Three-course dinner', 'qty' => 1, 'per_guest' => true, 'unit_price_cents' => 280_000, 'tax_bp' => 1600]);
            $this->ins('event_lines', ['event_id' => $ev, 'sort' => 2, 'kind' => 'service', 'description' => 'Soft drinks and water', 'qty' => 1, 'per_guest' => true, 'unit_price_cents' => 60_000, 'tax_bp' => 1600]);
            $this->ins('event_lines', ['event_id' => $ev, 'sort' => 3, 'kind' => 'venue', 'description' => 'Venue hire', 'qty' => 1, 'per_guest' => false, 'unit_price_cents' => 4_500_000, 'tax_bp' => 1600]);
        }
        $this->banquetingWeek($sites, $venue, $custs, $user);
    }

    /**
     * A busy fortnight around today, at varied hours, kinds, statuses, venues and sites, plus table reservations,
     * so the Daily, Weekly and Monthly calendar views have something to show. Times are entered as site-local (Nairobi) and stored UTC.
     */
    private function banquetingWeek(array $sites, array $venue, array $custs, int $user): void
    {
        $tz = 'Africa/Nairobi';
        $monday = now($tz)->startOfWeek();
        // [day offset from this Monday, start, hours, name, kind, status, guests, venue index, site index]
        $plan = [
            [0, '09:00', 3, 'Board Strategy Breakfast', 'corporate', 'confirmed', 14, 1, 0],
            [0, '12:30', 2, 'Kenya Airways Training Lunch', 'conference', 'confirmed', 18, 1, 1],
            [1, '10:00', 4, 'Annual Partners Conference', 'conference', 'confirmed', 95, 0, 0],
            [1, '11:00', 2, 'Insurance Roadshow Briefing', 'corporate', 'quoted', 16, 1, 0],
            [1, '18:30', 4, 'Wanjiru 40th Birthday', 'birthday', 'confirmed', 60, 0, 1],
            [2, '08:30', 3, 'Product Training Session', 'conference', 'quoted', 22, 1, 1],
            [2, '13:00', 3, 'Graduation Celebration Lunch', 'other', 'confirmed', 70, 0, 0],
            [2, '19:00', 4, 'Mwangi and Atieno Wedding Reception', 'wedding', 'confirmed', 120, 0, 0],
            [3, '10:30', 2, 'Sponsor Meet and Greet', 'corporate', 'enquiry', 25, 1, 0],
            [3, '17:00', 5, 'Safaricom Customer Appreciation Night', 'corporate', 'confirmed', 85, 0, 1],
            [4, '12:00', 3, 'Retirement Lunch for Mr. Otieno', 'other', 'quoted', 40, 0, 0],
            [4, '18:00', 5, 'Kamau Wedding Rehearsal Dinner', 'wedding', 'confirmed', 50, 0, 1],
            [5, '11:00', 4, 'Naomi Baby Shower', 'birthday', 'confirmed', 45, 0, 0],
            [5, '16:00', 7, 'Odhiambo Wedding', 'wedding', 'confirmed', 140, 0, 0],
            [5, '19:00', 3, 'Private Whisky Tasting', 'other', 'quoted', 20, 1, 1],
            [6, '13:00', 4, 'Church Fundraising Lunch', 'other', 'confirmed', 100, 0, 1],
            [7, '09:00', 8, 'Regional Sales Conference', 'conference', 'confirmed', 80, 0, 0],
            [8, '18:00', 4, 'Law Society Dinner', 'corporate', 'quoted', 55, 0, 1],
            [9, '19:00', 4, 'Achieng 25th Birthday', 'birthday', 'confirmed', 65, 0, 0],
            [10, '12:00', 3, 'Supplier Appreciation Lunch', 'corporate', 'confirmed', 35, 1, 0],
            [12, '17:00', 6, 'Mutua and Njeri Wedding', 'wedding', 'confirmed', 130, 0, 1],
            [-3, '19:00', 4, 'Hospital Staff Dinner', 'corporate', 'completed', 60, 0, 0],
            [-5, '11:00', 3, 'Class of 2016 Reunion', 'other', 'invoiced', 48, 0, 1],
            [-9, '18:00', 5, 'Kiprop Wedding Reception', 'wedding', 'invoiced', 110, 0, 0],
            [-12, '09:30', 6, 'Bank Quarterly Conference', 'conference', 'completed', 70, 0, 1],
            [14, '10:00', 5, 'Tech Founders Conference', 'conference', 'confirmed', 90, 0, 0],
            [19, '19:00', 4, 'Charity Auction Dinner', 'other', 'quoted', 100, 0, 1],
            [24, '18:00', 5, 'Kioko and Wambui Wedding', 'wedding', 'confirmed', 125, 0, 0],
        ];
        $seq = 100;
        foreach ($plan as [$off, $at, $hours, $name, $kind, $status, $guests, $vi, $si]) {
            $site = $sites[$si % count($sites)];
            $start = $monday->copy()->addDays($off)->setTimeFromTimeString($at)->utc();
            $done = in_array($status, ['completed', 'invoiced'], true);
            $ev = $this->ins('events', ['number' => 'EV-'.$start->format('Y').'-'.str_pad((string) (++$seq), 4, '0', STR_PAD_LEFT), 'site_id' => $site['id'], 'venue_id' => $venue[$site['id']][$vi], 'customer_id' => $custs[$seq % count($custs)],
                'name' => $name, 'kind' => $kind, 'starts_at' => $start, 'ends_at' => $start->copy()->addHours($hours), 'guests_expected' => $guests, 'guests_guaranteed' => in_array($status, ['confirmed', 'completed', 'invoiced'], true) ? $guests : null,
                'guests_final' => $done ? $guests : null, 'status' => $status, 'deposit_required_cents' => 3_000_000, 'created_by' => $user, 'confirmed_at' => in_array($status, ['confirmed', 'completed', 'invoiced'], true) ? $start->copy()->subDays(20) : null, 'created_at' => $start->copy()->subDays(30)]);
            $this->ins('event_lines', ['event_id' => $ev, 'sort' => 1, 'kind' => 'menu', 'description' => $kind === 'conference' ? 'Conference lunch and tea breaks' : 'Buffet menu', 'qty' => 1, 'per_guest' => true, 'unit_price_cents' => 250_000, 'tax_bp' => 1600]);
            $this->ins('event_lines', ['event_id' => $ev, 'sort' => 2, 'kind' => 'venue', 'description' => 'Venue hire', 'qty' => 1, 'per_guest' => false, 'unit_price_cents' => 3_500_000, 'tax_bp' => 1600]);
        }

        // table reservations over nine days, lunch and dinner
        $guestNames = ['Otieno', 'Wafula', 'Chebet', 'Mutiso', 'Karanja', 'Adhiambo', 'Kibet', 'Ndung\'u', 'Hassan', 'Mburu', 'Wekesa', 'Anyango'];
        $statuses = ['confirmed', 'confirmed', 'requested', 'confirmed', 'seated', 'confirmed'];
        $n = 0;
        foreach ($sites as $si => $site) {
            for ($d = -1; $d <= 8; $d++) {
                foreach (['13:00', '19:30'] as $k => $at) {
                    if (($d + $k + $si) % 3 === 0) {
                        continue;
                    }
                    $n++;
                    $start = $monday->copy()->addDays($d + 1)->setTimeFromTimeString($at)->addMinutes(($n % 3) * 15)->utc();
                    $past = $start->isPast();
                    $this->ins('reservations', ['number' => sprintf('RSV-%s-%06d', $site['code'] ?? 'DEM', 900 + $n), 'site_id' => $site['id'], 'venue_id' => null, 'guest_name' => $guestNames[$n % count($guestNames)].' party',
                        'phone' => '+2547'.str_pad((string) (10000000 + $n * 7919), 8, '0', STR_PAD_LEFT), 'party_size' => 2 + ($n % 6), 'starts_at' => $start, 'duration_min' => 90 + ($n % 2) * 30,
                        'status' => $past ? 'completed' : ($statuses[$n % count($statuses)] === 'seated' ? 'confirmed' : $statuses[$n % count($statuses)]), 'table_label' => 'T'.(1 + $n % 12), 'created_by' => $user]);
                }
            }
        }
    }
}
