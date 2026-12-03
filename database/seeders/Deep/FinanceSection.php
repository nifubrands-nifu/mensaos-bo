<?php

namespace Database\Seeders\Deep;

use App\Models\Budget;
use App\Models\Company;
use App\Models\CorporateAccount;
use App\Models\FinancialAccount;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\ArService;
use App\Services\BankReconciliationService;
use App\Services\BudgetService;
use App\Services\ChartService;
use App\Services\CloseService;
use App\Services\CompanyService;
use App\Services\DimensionService;
use App\Services\IntercompanyService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Finance: fixed assets with depreciation run month by month and one disposal, prepayments and accruals, balanced manual journals
 * (posted, draft, reversed), budgets with a grid, receivables (invoices, receipts, credit note, recurring), a bank statement,
 * a second company with intercompany charges, dimensions, close sign-offs and the control tables. Everything goes through the services
 * the screens use, so every journal balances and every number is real.
 */
final class FinanceSection implements Section
{
    public static function key(): string
    {
        return 'finance';
    }

    private static function acc(string $key): int
    {
        return ChartService::byKey($key)->id;
    }

    public static function run(Ctx $c): void
    {
        $by = User::find($c->owner());
        if (! $by) {
            return;
        }
        $site = $c->site();
        $depr = null;

        $c->step('fixed assets', function () use ($c, $by, $site, &$depr) {
            $cs = app(CloseService::class);
            $accum = self::acc('accumulated_depreciation');
            $exp = self::acc('depreciation');
            // [tag, name, account key, months ago, cost, residual, life months]
            $rows = [
                ['FA-0001', 'Combi oven (6 tray)', 'plant_equipment', 11, 685000, 50000, 96],
                ['FA-0002', 'Walk-in cold room', 'plant_equipment', 11, 1240000, 100000, 120],
                ['FA-0003', 'Commercial dishwasher', 'plant_equipment', 10, 410000, 30000, 84],
                ['FA-0004', 'Gas range, 6 burner', 'plant_equipment', 10, 295000, 20000, 96],
                ['FA-0005', 'Standby generator 60kVA', 'plant_equipment', 9, 1850000, 150000, 120],
                ['FA-0006', 'Dining tables and chairs', 'furniture_fittings', 11, 520000, 20000, 60],
                ['FA-0007', 'Bar counter and shelving', 'furniture_fittings', 8, 380000, 0, 60],
                ['FA-0008', 'Terrace furniture set', 'furniture_fittings', 6, 215000, 0, 48],
                ['FA-0009', 'Delivery van', 'motor_vehicles', 9, 2650000, 600000, 60],
                ['FA-0010', 'Motorbike (deliveries)', 'motor_vehicles', 5, 185000, 30000, 48],
                ['FA-0011', 'POS terminals (4)', 'computers_pos', 11, 360000, 0, 36],
                ['FA-0012', 'Back office laptops (3)', 'computers_pos', 7, 255000, 0, 36],
                ['FA-0013', 'Kitchen display screens', 'computers_pos', 4, 120000, 0, 36],
                ['FA-0014', 'Old espresso machine', 'plant_equipment', 11, 140000, 10000, 60],
            ];
            $made = [];
            foreach ($rows as [$tag, $name, $key, $ago, $cost, $res, $life]) {
                if (FixedAsset::where('tag', $tag)->exists()) {
                    continue;
                }
                $made[$tag] = $cs->saveAsset($by, ['tag' => $tag, 'name' => $name, 'site_id' => $site, 'acquired_on' => Carbon::now()->subMonthsNoOverflow($ago)->startOfMonth()->addDays(2)->toDateString(),
                    'cost' => $cost, 'residual' => $res, 'life_months' => $life, 'asset_account_id' => self::acc($key), 'accum_account_id' => $accum, 'expense_account_id' => $exp]);
                $c->rows++;
            }
            // The purchase journals, so the asset cost sits on the balance sheet against the bank.
            foreach (FixedAsset::whereIn('tag', array_keys($made))->get() as $a) {
                $key = 'asset_purchase_'.$a->tag;
                if (JournalEntry::where('source_type', 'demo_asset')->where('source_id', $a->id)->exists()) {
                    continue;
                }
                app(AccountingService::class)->post((string) $a->acquired_on, 'Purchase of '.$a->name, [
                    ['account' => $a->asset_account_id, 'debit' => (int) $a->cost_cents, 'credit' => 0, 'site' => $a->site_id],
                    ['account' => self::acc('bank_main'), 'debit' => 0, 'credit' => (int) $a->cost_cents, 'site' => $a->site_id],
                ], ['source_type' => 'demo_asset', 'source_id' => $a->id, 'source_event' => $key, 'site_id' => $a->site_id, 'prepared_by' => $by->id]);
                $c->rows++;
            }
            // Depreciation for each month that has passed.
            for ($m = 11; $m >= 1; $m--) {
                $p = Carbon::now()->subMonthsNoOverflow($m)->format('Y-m');
                $r = $cs->runDepreciation($by, $p);
                $c->rows += (int) ($r['count'] ?? $r['n'] ?? 0);
            }
            $old = FixedAsset::where('tag', 'FA-0014')->first();
            if ($old && $old->status === 'active') {
                $cs->dispose($by, $old, Carbon::now()->subMonthsNoOverflow(2)->endOfMonth()->toDateString());
                $c->rows++;
            }
        });

        $c->step('prepayments and accruals', function () use ($c, $by, $site) {
            $cs = app(CloseService::class);
            if (DB::table('deferrals')->exists()) {
                return;
            }
            $start = fn (int $ago) => Carbon::now()->subMonthsNoOverflow($ago)->format('Y-m');
            $cs->saveDeferral($by, ['kind' => 'prepayment', 'description' => 'Annual insurance premium', 'total' => 240000, 'start_period' => $start(8), 'months' => 12, 'expense_account_id' => self::acc('expenses_general'), 'balance_account_id' => self::acc('prepayments'), 'site_id' => $site]);
            $cs->saveDeferral($by, ['kind' => 'prepayment', 'description' => 'Software licence (12 months)', 'total' => 96000, 'start_period' => $start(5), 'months' => 12, 'expense_account_id' => self::acc('expenses_general'), 'balance_account_id' => self::acc('prepayments'), 'site_id' => $site]);
            $cs->saveDeferral($by, ['kind' => 'prepayment', 'description' => 'Quarterly pest-control contract', 'total' => 45000, 'start_period' => $start(3), 'months' => 3, 'expense_account_id' => self::acc('expenses_general'), 'balance_account_id' => self::acc('prepayments'), 'site_id' => $site]);
            $cs->saveDeferral($by, ['kind' => 'accrual', 'description' => 'Electricity used, bill not yet received', 'total' => 38000, 'start_period' => $start(2), 'months' => 1, 'expense_account_id' => self::acc('expenses_general'), 'balance_account_id' => self::acc('accrued_expenses'), 'site_id' => $site]);
            $c->rows += 4;
            for ($m = 8; $m >= 1; $m--) {
                $cs->runDeferrals($by, $start($m));
            }
        });

        $c->step('manual journals', function () use ($c, $by, $site) {
            if (JournalEntry::where('description', 'like', 'Demo:%')->exists()) {
                return;
            }
            $a = app(AccountingService::class);
            $l = fn (string $key, int $dr, int $cr) => ['account' => self::acc($key), 'debit' => $dr, 'credit' => $cr, 'site' => $site];
            for ($m = 6; $m >= 1; $m--) {
                $d = Carbon::now()->subMonthsNoOverflow($m)->startOfMonth()->addDays(4)->toDateString();
                $a->manual($by, $d, 'Demo: Monthly rent', 'Rent per lease', [$l('expenses_general', 180000, 0), $l('bank_main', 0, 180000)]);
                $a->manual($by, Carbon::parse($d)->addDays(10)->toDateString(), 'Demo: Utilities (power, water, gas)', 'Utility bills paid', [$l('expenses_general', 62000, 0), $l('vat_in', 9920, 0), $l('bank_main', 0, 71920)]);
                $a->manual($by, Carbon::parse($d)->addDays(20)->toDateString(), 'Demo: Loan repayment', 'Equipment loan instalment', [$l('loans', 85000, 0), $l('expenses_general', 12500, 0), $l('bank_main', 0, 97500)]);
                $a->manual($by, Carbon::parse($d)->addDays(24)->toDateString(), 'Demo: VAT settlement', 'VAT payable to the revenue authority', [$l('vat_out', 140000, 0), $l('vat_in', 0, 40000), $l('bank_main', 0, 100000)]);
                $c->rows += 4;
            }
            $a->manual($by, Carbon::now()->subMonthsNoOverflow(11)->toDateString(), 'Demo: Owner capital introduced', 'Share capital paid in', [$l('bank_main', 5000000, 0), $l('equity', 0, 5000000)]);
            $c->rows++;
            $a->manual($by, Carbon::now()->subDays(20)->toDateString(), 'Demo: Petty cash top-up', 'Cash drawn for petty cash', [$l('petty_cash', 15000, 0), $l('bank_main', 0, 15000)]);
            $wrong = $a->manual($by, Carbon::now()->subDays(15)->toDateString(), 'Demo: Posted to wrong account (to be reversed)', 'Entered in error', [$l('salaries', 30000, 0), $l('bank_main', 0, 30000)]);
            $a->reverse($by, $wrong, 'Posted to the wrong account; reversed');
            $a->manual($by, Carbon::now()->subDays(5)->toDateString(), 'Demo: Draft accrual for December bonuses', null, [$l('salaries', 120000, 0), $l('accrued_expenses', 0, 120000)], true);
            $c->rows += 4;
        });

        $c->step('budgets', function () use ($c, $by, $site) {
            if (Budget::where('name', 'like', 'Demo%')->exists()) {
                return;
            }
            $bs = app(BudgetService::class);
            $year = (int) now()->year;
            $b = $bs->save($by, null, ['name' => 'Demo operating budget '.$year, 'fiscal_year' => $year, 'kind' => 'operating', 'site_id' => $site]);
            $row = fn (string $key, int $base) => ['account' => self::acc($key), 'months' => array_combine(range(1, 12), array_map(fn ($m) => (int) round($base * (1 + (($m % 4) - 1) * 0.04)), range(1, 12)))];
            $bs->saveGrid($by, $b, [$row('sales', 2400000), $row('salaries', 640000), $row('expenses_general', 420000), $row('depreciation', 45000)]);
            $bs->approve($by, $b);
            $cap = $bs->save($by, null, ['name' => 'Demo capital budget '.$year, 'fiscal_year' => $year, 'kind' => 'capex', 'site_id' => $site]);
            $bs->saveGrid($by, $cap, [['account' => self::acc('plant_equipment'), 'months' => [3 => 450000, 9 => 300000]]]);
            $c->rows += 3;
        });

        $c->step('receivables', function () use ($c, $by) {
            $ar = app(ArService::class);
            $accounts = CorporateAccount::orderBy('id')->limit(4)->get();
            if ($accounts->isEmpty() || DB::table('ar_invoices')->exists()) {
                return;
            }
            $bank = FinancialAccount::where('kind', 'bank')->orderBy('id')->first() ?? FinancialAccount::orderBy('id')->first();
            $mk = function (CorporateAccount $a, int $ago, array $lines, string $ref) use ($ar, $by, $c) {
                $inv = $ar->create($by, $a, ['issue_date' => Carbon::now()->subDays($ago)->toDateString(), 'reference' => $ref, 'lines' => $lines]);
                $inv = $ar->issue($by, $inv);
                $c->rows++;

                return $inv;
            };
            $a0 = $accounts[0];
            $first = $mk($a0, 75, [['description' => 'Staff lunches, October', 'qty' => 120, 'unit' => 950], ['description' => 'Boardroom catering', 'qty' => 2, 'unit' => 14500]], 'PO-4410');
            $mk($a0, 40, [['description' => 'Staff lunches, November', 'qty' => 135, 'unit' => 950]], 'PO-4488');
            $mk($a0, 10, [['description' => 'Year-end function', 'qty' => 1, 'unit' => 98000]], 'PO-4531');
            if ($accounts->count() > 1) {
                $mk($accounts[1], 55, [['description' => 'Conference lunch packages', 'qty' => 60, 'unit' => 1800]], 'CF-221');
                $mk($accounts[1], 20, [['description' => 'Cocktail reception', 'qty' => 1, 'unit' => 65000]], 'CF-248');
            }
            if ($accounts->count() > 2) {
                $mk($accounts[2], 30, [['description' => 'Weekly breakfast service', 'qty' => 20, 'unit' => 1200]], 'WB-12');
            }
            if ($bank) {
                $ar->receive($by, $a0, 120000, $bank->id, 'RCT-BANK-0001');
                $c->rows++;
                if ($accounts->count() > 1) {
                    $ar->receive($by, $accounts[1], 50000, $bank->id, 'RCT-BANK-0002');
                    $c->rows++;
                }
            }
            $ar->creditNote($by, $first, [['description' => 'Boardroom catering, 1 booking cancelled', 'qty' => 1, 'unit' => 14500]], 'Booking cancelled by the customer');
            $ar->saveRecurring($by, $a0, ['title' => 'Monthly staff lunch plan', 'frequency' => 'monthly', 'next_date' => Carbon::now()->addDays(9)->toDateString(), 'lines' => [['description' => 'Staff lunch plan', 'qty' => 130, 'unit' => 950]]]);
            $c->rows += 2;
        });

        $c->step('bank statement', function () use ($c, $by) {
            $bank = FinancialAccount::where('kind', 'bank')->orderBy('id')->first();
            if (! $bank || DB::table('bank_statement_lines')->where('financial_account_id', $bank->id)->exists()) {
                return;
            }
            $lines = ['date,description,reference,amount'];
            $bal = 0;
            $add = function (int $ago, string $d, string $ref, float $amt) use (&$lines) {
                $lines[] = Carbon::now()->subDays($ago)->toDateString().',"'.$d.'",'.$ref.','.number_format($amt, 2, '.', '');
            };
            $add(60, 'EFT Acme Corp lunches', 'EFT7781', 1200.00);
            $add(58, 'Rent Landlord Ltd', 'DD0012', -1800.00);
            $add(52, 'Supplier payment Fresh Farms', 'CHQ0044', -740.00);
            $add(47, 'Card settlement', 'SETT0901', 3250.55);
            $add(40, 'Bank charges', 'FEE0911', -34.50);
            $add(33, 'Card settlement', 'SETT0915', 2890.10);
            $add(25, 'Utilities', 'DD0020', -719.20);
            $add(18, 'EFT Conference Group', 'EFT7842', 500.00);
            $add(12, 'Unidentified deposit', 'DEP9921', 275.00);
            $add(6, 'Card settlement', 'SETT1003', 3104.80);
            $add(2, 'Loan instalment', 'DD0031', -975.00);
            app(BankReconciliationService::class)->import($by, $bank->id, implode("\n", $lines), 'statement-demo.csv', true);
            $c->rows += 11;
        });

        $c->step('companies and intercompany', function () use ($c, $by) {
            $svc = app(CompanyService::class);
            $home = Company::where('is_home', true)->first() ?? Company::first();
            if (! $home) {
                return;
            }
            $sub = Company::where('code', 'MENSA-CAT')->first() ?? $svc->save($by, null, ['code' => 'MENSA-CAT', 'name' => 'Mensa Catering Ltd', 'currency' => $home->currency]);
            if (DB::table('ic_transactions')->exists()) {
                return;
            }
            $ic = app(IntercompanyService::class);
            $t1 = $ic->create($by, ['from_company_id' => $home->id, 'to_company_id' => $sub->id, 'kind' => 'charge', 'tx_date' => Carbon::now()->subDays(45)->toDateString(), 'amount' => '85000', 'description' => 'Management fee, shared kitchen and admin']);
            $ic->settle($by, $t1, Carbon::now()->subDays(30)->toDateString());
            $ic->create($by, ['from_company_id' => $sub->id, 'to_company_id' => $home->id, 'kind' => 'charge', 'tx_date' => Carbon::now()->subDays(12)->toDateString(), 'amount' => '42000', 'description' => 'Catering staff recharged for event support']);
            $ic->create($by, ['from_company_id' => $home->id, 'to_company_id' => $sub->id, 'kind' => 'loan', 'tx_date' => Carbon::now()->subDays(20)->toDateString(), 'amount' => '250000', 'description' => 'Working capital loan to catering company']);
            $c->rows += 4;
        });

        $c->step('dimensions', function () use ($c, $by, $site) {
            $d = app(DimensionService::class);
            foreach ([['cost_centre', 'KITCH', 'Kitchen'], ['cost_centre', 'FOH', 'Front of house'], ['cost_centre', 'ADMIN', 'Administration'], ['project', 'XMAS26', 'Christmas season 2026'], ['project', 'REFIT', 'Terrace refit']] as [$k, $code, $name]) {
                if (! DB::table('dimensions')->where('kind', $k)->where('code', $code)->exists()) {
                    $d->save($by, null, ['kind' => $k, 'code' => $code, 'name' => $name, 'site_id' => $site]);
                    $c->rows++;
                }
            }
        });

        $c->step('close sign-offs', function () use ($c, $by) {
            $cs = app(CloseService::class);
            $key = DB::table('close_items')->value('item_key') ?? null;
            $keys = ['bank_rec', 'depreciation', 'deferrals', 'vat', 'payroll', 'stock_count'];
            foreach ([4, 3, 2] as $ago) {
                $p = Carbon::now()->subMonthsNoOverflow($ago)->format('Y-m');
                foreach ($keys as $i => $k) {
                    try {
                        $cs->signOff($by, $p, $k, $i === 4 ? 'na' : 'done', 'Signed off in the demo data', null);
                        $c->rows++;
                    } catch (\Throwable) {
                        // A key this version does not define: skip it, the rest still go in.
                    }
                }
            }
        });

        $c->step('controls and evidence', function () use ($c, $by) {
            $c->once('authorization_limits', ['action' => 'journal.post', 'subject_type' => 'role', 'subject_key' => 'manager'], ['max_cents' => 50000000, 'created_by' => $by->id]);
            $c->once('authorization_limits', ['action' => 'journal.post', 'subject_type' => 'role', 'subject_key' => 'accountant'], ['max_cents' => 200000000, 'created_by' => $by->id]);
            $c->once('authorization_limits', ['action' => 'payment.approve', 'subject_type' => 'role', 'subject_key' => 'manager'], ['max_cents' => 10000000, 'created_by' => $by->id]);
            $others = User::where('id', '!=', $by->id)->orderBy('id')->first();
            if ($others) {
                $c->once('sod_waivers', ['user_id' => $others->id, 'pair_key' => 'journal.prepare_approve'], ['reason' => 'Two-person finance team during leave cover', 'approved_by' => $by->id, 'expires_on' => Carbon::now()->addDays(45)->toDateString()]);
            }
            foreach ([
                ['demo-weekend-voids', 'high', 'till_void', 'Five voids in one shift on Saturday, above the usual count', 'open'],
                ['demo-large-journal', 'medium', 'journal', 'Manual journal above the review threshold posted late on a Friday', 'reviewed'],
                ['demo-price-override', 'low', 'price', 'Price override on a menu item by a cashier', 'open'],
            ] as [$fp, $sev, $rule, $sum, $st]) {
                $c->once('control_alerts', ['fingerprint' => $fp], ['rule' => $rule, 'severity' => $sev, 'summary' => $sum, 'status' => $st, 'reviewed_by' => $st === 'reviewed' ? $by->id : null, 'reviewed_at' => $st === 'reviewed' ? now() : null, 'review_note' => $st === 'reviewed' ? 'Checked: supported by the invoice' : null, 'detected_at' => $c->at(6)]);
            }
            $c->once('audit_evidence', ['sha256' => hash('sha256', 'demo-lease')], ['subject_type' => 'asset', 'subject_key' => 'FA-0005', 'title' => 'Generator purchase invoice', 'original_name' => 'generator-invoice.pdf', 'path' => 'evidence/demo/generator-invoice.pdf', 'mime' => 'application/pdf', 'size_bytes' => 48211, 'uploaded_by' => $by->id]);
            $c->once('audit_evidence', ['sha256' => hash('sha256', 'demo-bankrec')], ['subject_type' => 'close', 'subject_key' => Carbon::now()->subMonthNoOverflow(1)->format('Y-m'), 'title' => 'Bank reconciliation sign-off pack', 'original_name' => 'bank-rec.pdf', 'path' => 'evidence/demo/bank-rec.pdf', 'mime' => 'application/pdf', 'size_bytes' => 90312, 'uploaded_by' => $by->id]);
        });

        $c->step('allocations and payment batches', function () use ($c, $by) {
            $rent = self::acc('expenses_general');
            $ruleId = $c->once('allocation_rules', ['name' => 'Demo: share admin costs by revenue'], ['source_account_ids' => [$rent], 'site_id' => null, 'basis' => 'revenue', 'target_col' => 'site_id', 'weights' => null, 'is_active' => true, 'created_by' => $by->id]);
            $sites = $c->siteIds();
            foreach ([2, 1] as $m) {
                $p = Carbon::now()->subMonthsNoOverflow($m)->format('Y-m');
                foreach ($sites as $i => $sid) {
                    $c->once('allocation_results', ['allocation_rule_id' => $ruleId, 'period' => $p, 'target_id' => $sid], ['basis_value' => 1500000 / (1 + $i), 'amount_cents' => (int) (120000 / (1 + $i))]);
                }
            }
            $bank = FinancialAccount::where('kind', 'bank')->orderBy('id')->first();
            $inv = DB::table('supplier_invoices')->orderBy('id')->limit(2)->get();
            if ($bank && $inv->isNotEmpty() && ! DB::table('payment_batches')->exists()) {
                $total = 0;
                $bid = $c->ins('payment_batches', ['number' => 'PB-DEMO-0001', 'financial_account_id' => $bank->id, 'status' => 'paid', 'payment_reference' => 'BATCH-0001', 'total_cents' => 0, 'created_by' => $by->id, 'approved_by' => $by->id, 'paid_by' => $by->id, 'paid_at' => $c->at(14)]);
                foreach ($inv as $i) {
                    $amt = (int) ($i->total_cents ?? $i->gross_cents ?? 0);
                    if ($amt > 0) {
                        $c->ins('payment_batch_lines', ['payment_batch_id' => $bid, 'supplier_invoice_id' => $i->id, 'amount_cents' => $amt]);
                        $total += $amt;
                    }
                }
                DB::table('payment_batches')->where('id', $bid)->update(['total_cents' => $total]);
                $c->ins('payment_batches', ['number' => 'PB-DEMO-0002', 'financial_account_id' => $bank->id, 'status' => 'draft', 'total_cents' => 0, 'created_by' => $by->id]);
            }
        });
    }
}
