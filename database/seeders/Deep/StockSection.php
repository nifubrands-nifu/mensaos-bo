<?php

namespace Database\Seeders\Deep;

use App\Models\Employee;
use App\Models\StockCount;
use App\Models\StockItem;
use App\Models\StockTransfer;
use App\Models\Storage;
use App\Models\SupplierReturn;
use App\Models\ToleranceRule;
use App\Models\User;
use App\Models\WriteOff;
use App\Services\ConsumptionPolicyService;
use App\Services\CustodyService;
use App\Services\ProductionService;
use App\Services\RequisitionService;
use App\Services\StockControlService;
use App\Services\StockTakePlanService;
use App\Services\StorageRequisitionService;
use App\Services\StorageTransferService;
use App\Services\SupplierReturnService;
use App\Services\ToleranceService;
use App\Services\WriteOffService;
use Illuminate\Support\Facades\DB;

/**
 * Every stock movement document, made through the services the screens use (so ledgers, balances, numbering, audit and approvals are real):
 * counts (approved, cancelled, waiting), site-to-site transfers (received in full, short, in transit), requisitions, storage requisitions and
 * transfers, write-offs, supplier returns, substitutions, custody handovers, tolerance rules, count plans, consumption policies and batches.
 * Documents and the ledger rows they wrote are dated back over the last 60 days.
 */
final class StockSection implements Section
{
    public static function key(): string
    {
        return 'stock';
    }

    /** Run a service call and move the documents and ledger rows it wrote to $ago days back. */
    private static function dated(int $ago, string $table, callable $fn): mixed
    {
        $before = (int) DB::table('stock_ledger')->max('id');
        $res = $fn();
        $when = now()->subDays($ago)->setTime(mt_rand(8, 18), mt_rand(0, 55))->toDateTimeString();
        DB::table('stock_ledger')->where('id', '>', $before)->update(['created_at' => $when]);
        if ($res instanceof \Illuminate\Database\Eloquent\Model && $res->getKey() && \Illuminate\Support\Facades\Schema::hasColumn($table, 'created_at')) {
            DB::table($table)->where('id', $res->getKey())->update(['created_at' => $when]);
        }

        return $res;
    }

    private static function item(string $code): int
    {
        return (int) StockItem::where('code', $code)->value('id');
    }

    private static function lines(array $qty): array
    {
        $out = [];
        foreach ($qty as $code => $q) {
            if ($id = self::item($code)) {
                $out[] = ['stock_item_id' => $id, 'qty' => $q];
            }
        }

        return $out;
    }

    private static function storage(int $site, string $code): int
    {
        $q = fn () => Storage::where('site_id', $site)->where('is_active', true);
        $kind = ['MAIN' => 'store', 'KIT' => 'kitchen', 'BAR' => 'bar'][$code] ?? null;

        // The code first, then the kind of storage, then the site's default, then any active one: sites set up by hand use their own codes.
        return (int) ($q()->where('code', $code)->value('id')
            ?: ($kind ? $q()->where('kind', $kind)->orderBy('id')->value('id') : null)
            ?: $q()->orderByDesc('is_default')->orderBy('id')->value('id'));
    }

    /** Give every site's main store some of every item, so transfers, write-offs, returns and substitutions have stock to move. */
    private static function stockUp(Ctx $c, User $owner, array $sites): void
    {
        foreach ($sites as $sid) {
            $main = self::storage($sid, 'MAIN');
            if (! $main) {
                continue;
            }
            foreach (StockItem::where('is_active', true)->get() as $it) {
                $on = (float) DB::table('stock_ledger')->where('site_id', $sid)->where('storage_id', $main)->where('stock_item_id', $it->id)->sum('qty');
                if ($on < 40) {
                    \App\Models\StockLedger::create(['site_id' => $sid, 'storage_id' => $main, 'stock_item_id' => $it->id, 'qty' => 60 - $on, 'unit_cost_cents' => $it->estimated_cost_cents ?? 50000,
                        'type' => 'adjustment', 'reason' => 'Opening stock (demo)', 'user_id' => $owner->id, 'created_at' => $c->at(50)]);
                    $c->rows++;
                }
            }
        }
    }

    public static function run(Ctx $c): void
    {
        $owner = User::find($c->owner());
        $sites = $c->siteIds();
        if (! $owner || count($sites) < 1) {
            return;
        }
        [$a, $b] = [$sites[0], $sites[1] ?? $sites[0]];
        $emp = Employee::orderBy('id')->limit(6)->pluck('id')->all();

        $c->step('opening stock for every item', fn () => self::stockUp($c, $owner, $sites));

        $c->step('tolerance rules', function () use ($c, $owner, $sites) {
            $svc = app(ToleranceService::class);
            foreach ($sites as $sid) {
                if (ToleranceRule::where('site_id', $sid)->exists()) {
                    continue;
                }
                $r = $svc->save($owner, null, ['site_id' => $sid, 'scope' => 'site', 'basis' => 'usage_pct', 'allowed' => 2.5, 'amber_multiple' => 2, 'name' => 'Standard loss allowance', 'effective_from' => $c->day(70)]);
                $svc->save($owner, null, ['site_id' => $sid, 'scope' => 'storage', 'storage_id' => self::storage($sid, 'BAR'), 'basis' => 'purchase_pct', 'allowed' => 1.5, 'amber_multiple' => 2, 'name' => 'Bar breakage allowance', 'effective_from' => $c->day(70)]);
                foreach (array_slice(Employee::pluck('id')->all(), 0, 2) as $e) {
                    try {
                        $svc->acknowledge($owner, $r, (int) $e);
                    } catch (\Throwable) {
                    }
                }
            }
        });

        $c->step('count plans and consumption policies', function () use ($owner, $sites) {
            $plan = app(StockTakePlanService::class);
            $pol = app(ConsumptionPolicyService::class);
            foreach ($sites as $sid) {
                if (! DB::table('stock_take_rules')->where('site_id', $sid)->exists()) {
                    $plan->save($owner, null, ['site_id' => $sid, 'name' => 'Closing count', 'starts_at' => '22:00', 'ends_at' => '23:45', 'takes' => 1, 'days' => [1, 2, 3, 4, 5, 6, 7], 'storage_id' => self::storage($sid, 'BAR'), 'user_ids' => [$owner->id], 'notes' => 'Bar closing count']);
                    $plan->save($owner, null, ['site_id' => $sid, 'name' => 'Opening kitchen count', 'starts_at' => '06:00', 'ends_at' => '09:00', 'takes' => 2, 'days' => [1, 3, 5], 'storage_id' => self::storage($sid, 'KIT'), 'user_ids' => [$owner->id]]);
                }
                if (! DB::table('consumption_policies')->where('site_id', $sid)->exists()) {
                    $pol->save($owner, null, ['storage_id' => self::storage($sid, 'KIT'), 'treatment' => 'inventory']);
                }
            }
        });

        $c->step('stock counts', function () use ($owner, $sites) {
            if (DB::table('stock_counts')->exists()) {
                return;
            }
            $svc = app(StockControlService::class);
            foreach ($sites as $k => $sid) {
                foreach ([[34, 'approve'], [17, 'approve'], [8, 'cancel'], [2, 'submit']] as [$ago, $end]) {
                    $storage = $k % 2 ? 'BAR' : 'KIT';
                    $cnt = self::dated($ago, 'stock_counts', fn () => $svc->startCount($owner, $sid, 'Demo count', self::storage($sid, $storage)));
                    $counted = [];
                    foreach (DB::table('stock_count_lines')->where('stock_count_id', $cnt->id)->get() as $i => $l) {
                        if ((float) $l->expected_qty <= 0 && $i % 3) {
                            continue;
                        }
                        $counted[$l->id] = round(max(0, (float) $l->expected_qty * [1, 1, 0.97, 0.94, 1.02, 1][$i % 6]), 3);
                    }
                    $svc->saveCounts($owner, $cnt, $counted);
                    try {
                        if ($end === 'cancel') {
                            $svc->countAction($owner, $cnt, 'cancel', 'Counted in the wrong storage');
                        } else {
                            $svc->countAction($owner, $cnt, 'submit');
                            $end === 'approve' && self::dated($ago, 'stock_counts', fn () => $svc->countAction($owner, StockCount::find($cnt->id), 'approve'));
                        }
                    } catch (\Throwable $e) {
                        // an approval that needs a variance decision first stays submitted: that is a real state too
                    }
                    DB::table('stock_counts')->where('id', $cnt->id)->update(['created_at' => now()->subDays($ago)->setTime(22, 0)]);
                }
            }
        });

        $c->step('site transfers', function () use ($owner, $a, $b) {
            if ($a === $b || DB::table('stock_transfers')->exists()) {
                return;
            }
            $svc = app(StockControlService::class);
            foreach ([[40, 'full', ['TOMA' => 12, 'ONIO' => 6]], [22, 'short', ['FLOU' => 25, 'OIL' => 8]], [9, 'full', ['CHKN' => 6]], [1, 'transit', ['POTA' => 20]]] as [$ago, $mode, $q]) {
                $t = self::dated($ago, 'stock_transfers', fn () => $svc->saveTransfer($owner, null, $a, $b, self::lines($q), 'Demo inter-site transfer'));
                self::dated($ago, 'stock_transfers', fn () => $svc->sendOrCancel($owner, StockTransfer::find($t->id), 'send'));
                if ($mode === 'transit') {
                    continue;
                }
                $t = StockTransfer::with('lines')->find($t->id);
                $qtys = $mode === 'short' ? $t->lines->mapWithKeys(fn ($l) => [$l->id => round($l->qty * 0.92, 3)])->all() : [];
                self::dated($ago - 1 > 0 ? $ago - 1 : 0, 'stock_transfers', fn () => $svc->receiveTransfer($owner, $t, $qtys, $mode === 'short' ? 'Two sacks arrived damaged' : null));
            }
            $d = self::dated(30, 'stock_transfers', fn () => $svc->saveTransfer($owner, null, $b, $a, self::lines(['RICE' => 5]), 'Cancelled before sending'));
            $svc->sendOrCancel($owner, $d, 'cancel', 'Not needed any more');
        });

        $c->step('requisitions between sites', function () use ($owner, $a, $b) {
            if ($a === $b || DB::table('requisitions')->exists()) {
                return;
            }
            $svc = app(RequisitionService::class);
            $tomorrow = now()->addDay()->toDateString();
            $mk = fn (array $q, string $n) => $svc->save($owner, null, $b, $a, $tomorrow, $n, self::lines($q));
            $r = self::dated(26, 'requisitions', fn () => $mk(['TOMA' => 10, 'LETT' => 6], 'Weekend top-up'));
            $svc->submit($owner, $r);
            $svc->approve($owner, $r->fresh(), [], null);
            try {
                $svc->fulfil($owner, $r->fresh());
            } catch (\Throwable) {
            }
            $r = self::dated(12, 'requisitions', fn () => $mk(['MILK' => 12], 'Milk for the week'));
            $svc->submit($owner, $r);
            $svc->reject($owner, $r->fresh(), 'Karen is short of milk too');
            $r = self::dated(5, 'requisitions', fn () => $mk(['SUGA' => 4], 'Sugar'));
            $svc->submit($owner, $r->fresh());
            self::dated(3, 'requisitions', fn () => $mk(['EGGS' => 4], 'Draft not yet sent'));
            $r = self::dated(15, 'requisitions', fn () => $mk(['ONIO' => 5], 'Cancelled'));
            $svc->cancel($owner, $r->fresh(), 'Found stock in the cold room');
        });

        $c->step('storage requisitions and transfers', function () use ($owner, $sites) {
            if (DB::table('storage_transfers')->exists()) {
                return;
            }
            $req = app(StorageRequisitionService::class);
            $tr = app(StorageTransferService::class);
            foreach ($sites as $k => $sid) {
                $main = self::storage($sid, 'MAIN');
                $kit = self::storage($sid, 'KIT');
                $r = self::dated(20, 'storage_requisitions', fn () => $req->request($owner, $sid, $main, $kit, self::lines(['TOMA' => 15, 'ONIO' => 6]), 'Kitchen morning requisition'));
                $r = self::dated(20, 'storage_requisitions', fn () => $req->approve($owner, $r, [], null));
                self::dated(20, 'storage_requisitions', fn () => $req->issue($owner, $r));
                $r = self::dated(11, 'storage_requisitions', fn () => $req->request($owner, $sid, $main, $kit, self::lines(['OIL' => 5]), 'Rejected request'));
                $req->close($owner, $r, 'reject', 'Use the oil already in the kitchen first');
                $r = self::dated(4, 'storage_requisitions', fn () => $req->request($owner, $sid, $main, $kit, self::lines(['CHKN' => 8, 'FISH' => 5]), 'Weekend protein'));
                $req->approve($owner, $r, [], null);
                self::dated(2, 'storage_requisitions', fn () => $req->request($owner, $sid, $main, $kit, self::lines(['BEEF' => 6]), 'Waiting for approval'));
                $t = self::dated(16, 'storage_transfers', fn () => $tr->transfer($owner, $sid, $main, $kit, self::lines(['POTA' => 25, 'FLOU' => 10]), 'Daily issue', 'demo-st-'.$sid.'-1'));
                self::dated(15, 'storage_transfers', fn () => $tr->returnStock($owner, $t, $main, self::lines(['FLOU' => 3]), 'Unused flour returned'));
                $t2 = self::dated(7, 'storage_transfers', fn () => $tr->transfer($owner, $sid, $main, $kit, self::lines(['CHKN' => 4]), 'Entered twice by mistake', 'demo-st-'.$sid.'-2'));
                $tr->void($owner, $t2, 'Duplicate of the earlier issue');
                if ($k === 0) {
                    break;
                }
            }
        });

        $c->step('write-offs', function () use ($owner, $sites) {
            if (DB::table('write_offs')->exists()) {
                return;
            }
            $svc = app(WriteOffService::class);
            foreach ($sites as $sid) {
                $kit = self::storage($sid, 'KIT');
                $bar = self::storage($sid, 'BAR');
                foreach ([[31, 'spoilage', $kit, ['TOMA' => 2.5, 'LETT' => 2], 'post'], [24, 'expiry', $kit, ['MILK' => 3], 'post'], [18, 'breakage', $bar, ['WINE' => 1, 'SODA' => 1], 'post'], [10, 'sample', $kit, ['COFE' => 0.2], 'post'],
                    [6, 'theft', $bar, ['GIN' => 1], 'void'], [3, 'spoilage', $kit, ['EGGS' => 1], 'cancel'], [1, 'other', $kit, ['ONIO' => 1], 'draft']] as [$ago, $reason, $stor, $q, $act]) {
                    $w = self::dated($ago, 'write_offs', fn () => $svc->save($owner, null, $sid, $stor, $reason, $reason === 'other' ? 'Burnt in the oven' : 'Demo write-off', self::lines($q)));
                    if ($act === 'post' || $act === 'void') {
                        self::dated($ago, 'write_offs', fn () => $svc->act($owner, WriteOff::find($w->id), 'post'));
                    }
                    $act === 'void' && $svc->act($owner, WriteOff::find($w->id), 'void', 'Found again behind the shelf');
                    $act === 'cancel' && $svc->act($owner, WriteOff::find($w->id), 'cancel', 'Entered by mistake');
                }
            }
        });

        $c->step('supplier returns', function () use ($owner, $sites) {
            if (DB::table('supplier_returns')->exists()) {
                return;
            }
            $svc = app(SupplierReturnService::class);
            $sup = DB::table('suppliers')->orderBy('id')->pluck('id')->all();
            foreach ($sites as $k => $sid) {
                $main = self::storage($sid, 'MAIN');
                $r = self::dated(21, 'supplier_returns', fn () => $svc->save($owner, null, $sid, $sup[$k % count($sup)], $main, null, 'Delivered damaged', [['stock_item_id' => self::item('TOMA'), 'qty' => 5, 'credit_price' => 80], ['stock_item_id' => self::item('LETT'), 'qty' => 3, 'credit_price' => 55]]));
                self::dated(21, 'supplier_returns', fn () => $svc->act($owner, SupplierReturn::find($r->id), 'post', null, 'CN-'.(7000 + $k)));
                $r = self::dated(8, 'supplier_returns', fn () => $svc->save($owner, null, $sid, $sup[$k % count($sup)], $main, null, 'Wrong item delivered', [['stock_item_id' => self::item('OIL'), 'qty' => 4, 'credit_price' => 310]]));
                $svc->act($owner, SupplierReturn::find($r->id), 'cancel', 'Supplier collected it instead');
                self::dated(2, 'supplier_returns', fn () => $svc->save($owner, null, $sid, $sup[$k % count($sup)], $main, null, 'Short dated', [['stock_item_id' => self::item('CHSE'), 'qty' => 2, 'credit_price' => 1150]]));
            }
        });

        $c->step('substitutions', function () use ($c, $owner, $sites) {
            if (DB::table('stock_substitutions')->exists()) {
                return;
            }
            $prod = app(ProductionService::class);
            foreach ($sites as $sid) {
                self::dated(13, 'stock_substitutions', fn () => $prod->substitute($owner, $sid, self::storage($sid, 'MAIN'), StockItem::where('code', 'BEEF')->first(), StockItem::where('code', 'BEEFM')->first(), 4, 4, 'Rump out of stock: mince used for the burgers'));
                self::dated(5, 'stock_substitutions', fn () => $prod->substitute($owner, $sid, self::storage($sid, 'MAIN'), StockItem::where('code', 'FISH')->first(), StockItem::where('code', 'CHKN')->first(), 3, 3, 'No tilapia delivered'));
            }
        });

        $c->step('custody handovers', function () use ($owner, $sites, $emp) {
            if (count($emp) < 4 || DB::table('custody_periods')->exists()) {
                return;
            }
            $svc = app(CustodyService::class);
            foreach ($sites as $k => $sid) {
                $st = Storage::find(self::storage($sid, 'BAR'));
                $svc->setInitial($owner, $st, [$emp[0], $emp[1]]);
                if ($k === 0) {
                    try {
                        $h = $svc->start($owner, $st, [$emp[2], $emp[3]], 'Shift change handover');
                        $svc->sign($owner, $h->fresh());
                    } catch (\Throwable) {
                    }
                }
            }
        });

        $c->step('batches with expiry dates', function () use ($c, $sites) {
            if (DB::table('stock_batches')->exists()) {
                return;
            }
            foreach (['MILK', 'CREA', 'CHSE', 'EGGS'] as $code) {
                DB::table('stock_items')->where('code', $code)->update(['tracks_batches' => true]);
            }
            $plan = [['MILK', 'MK-2611A', -3, 'expired'], ['MILK', 'MK-2611B', 4, 'ok'], ['CREA', 'CR-2611', 6, 'ok'], ['CHSE', 'CH-2610', 2, 'ok'], ['CHSE', 'CH-2611', 25, 'ok'], ['EGGS', 'EG-2611', 9, 'ok'], ['EGGS', 'EG-2609', 1, 'hold']];
            foreach ($sites as $sid) {
                foreach ($plan as [$code, $no, $days, $status]) {
                    $id = self::item($code);
                    $id && $c->ins('stock_batches', ['site_id' => $sid, 'storage_id' => self::storage($sid, 'KIT'), 'stock_item_id' => $id, 'batch_no' => $no.'-'.$sid, 'expiry_date' => $c->day(-$days), 'received_at' => $c->at(12),
                        'qty_in' => 20, 'qty_left' => $status === 'expired' ? 6 : 12, 'unit_cost_cents' => StockItem::find($id)->estimated_cost_cents, 'temperature_c' => 3.5, 'status' => $status, 'note' => $status === 'hold' ? 'Held: damaged cartons' : null]);
                }
            }
        });
    }
}
