<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\FxRate;
use App\Models\Setting;
use App\Models\Site;
use App\Services\AccountingService;
use App\Services\ChartService;
use App\Services\CompanyService;
use App\Services\FinanceReportService;
use App\Services\GroupReportService;
use App\Services\IntercompanyService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Companies, intercompany charges in two currencies, and the group accounts. */
class GroupConsolidationTest extends TestCase
{
    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        } catch (ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }

    /** @return array{0: \App\Models\User, 1: Company, 2: Company, 3: Site, 4: Site} */
    private function world(): array
    {
        $o = $this->user('owner');
        foreach ([['KES', 'Kenya shilling', 'KSh'], ['USD', 'US dollar', '$']] as [$c, $n, $s]) {
            Currency::updateOrCreate(['code' => $c], ['name' => $n, 'symbol' => $s, 'minor_units' => 2, 'is_active' => true]);
        }
        Setting::put('reporting_currency', 'KES');
        FxRate::create(['base' => 'USD', 'quote' => 'KES', 'rate_e8' => 13000000000, 'kind' => 'reference', 'source' => 'manual', 'effective_at' => now()->subYear(), 'status' => 'approved']);
        [$ke] = $this->site('KE1');
        $us = Site::create(['code' => 'US1', 'name' => 'Site US1', 'timezone' => 'UTC', 'currency' => 'USD', 'is_active' => true]);
        $svc = app(CompanyService::class);
        $a = $svc->save($o, null, ['code' => 'KE', 'name' => 'Mensa Kenya', 'currency' => 'KES', 'is_home' => 1]);
        $b = $svc->save($o, null, ['code' => 'US', 'name' => 'Mensa US', 'currency' => 'USD']);
        $svc->assignSite($o, $ke, $a);
        $svc->assignSite($o, $us, $b);

        return [$o, $a, $b, $ke, $us];
    }

    private function sale(Site $site, int $cents): void
    {
        $k = fn ($x) => ChartService::byKey($x)->id;
        app(AccountingService::class)->post(now()->toDateString(), 'Sales '.$site->code, [['account' => $k('bank_main'), 'debit' => $cents, 'credit' => 0, 'site' => $site->id], ['account' => $k('sales'), 'debit' => 0, 'credit' => $cents, 'site' => $site->id]], ['source_type' => 'test_sale', 'source_id' => $site->id, 'source_event' => 'x', 'site_id' => $site->id]);
    }

    public function test_a_site_must_use_its_companys_currency(): void
    {
        [$o, $a, $b, $ke] = $this->world();
        $this->assertSame('INVALID', $this->code(fn () => app(CompanyService::class)->assignSite($o, $ke, $b)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => app(CompanyService::class)->save($this->user('cashier'), null, ['code' => 'X', 'name' => 'X', 'currency' => 'KES'])));
    }

    public function test_a_charge_posts_in_both_currencies_and_settles(): void
    {
        [$o, $a, $b] = $this->world();
        $svc = app(IntercompanyService::class);
        $t = $svc->create($o, ['from_company_id' => $a->id, 'to_company_id' => $b->id, 'kind' => 'charge', 'tx_date' => now()->toDateString(), 'amount' => '13000.00', 'description' => 'Head office services']);
        $this->assertSame(1300000, (int) $t->from_cents);
        $this->assertSame(10000, (int) $t->to_cents);
        $this->assertNotNull($t->from_entry_id);
        $this->assertNotNull($t->to_entry_id);
        $this->assertSame('INVALID', $this->code(fn () => $svc->create($o, ['from_company_id' => $a->id, 'to_company_id' => $a->id, 'kind' => 'charge', 'amount' => '1', 'description' => 'x'])));
        $svc->settle($o, $t);
        $this->assertSame('settled', $t->fresh()->status);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->settle($o, $t->fresh())));
    }

    public function test_the_group_accounts_balance_and_remove_intercompany(): void
    {
        [$o, $a, $b, $ke, $us] = $this->world();
        $this->sale($ke, 2000000);
        $this->sale($us, 10000);
        app(IntercompanyService::class)->create($o, ['from_company_id' => $a->id, 'to_company_id' => $b->id, 'kind' => 'charge', 'tx_date' => now()->toDateString(), 'amount' => '13000.00', 'description' => 'Services']);
        $rep = app(FinanceReportService::class);
        $tb = $rep->run($o, 'consolidated_trial_balance', []);
        $last = end($tb['rows']);
        $this->assertSame('Total', $last['name']);
        $this->assertSame($last['debit'], $last['credit']);
        $this->assertNotContains('Intercompany income', array_column($tb['rows'], 'name'));
        $is = $rep->run($o, 'consolidated_income_statement', []);
        $profit = end($is['rows']);
        $this->assertSame('Profit', $profit['name']);
        $this->assertSame(2000000 + 1300000, $profit['total']);
        $bs = $rep->run($o, 'consolidated_balance_sheet', []);
        $this->assertSame(0, end($bs['rows'])['amount']);
        $ib = $rep->run($o, 'intercompany_balances', []);
        $this->assertSame(1300000, $ib['rows'][0]['owed']);
        $this->assertSame(0, $ib['rows'][0]['diff']);
        $el = $rep->run($o, 'elimination_schedule', []);
        $this->assertSame(0, end($el['rows'])['net']);
        $cmp = $rep->run($o, 'company_comparison', []);
        $this->assertSame(3300000, array_sum(array_column($cmp['rows'], 'revenue')));
        $this->assertCount(2, $rep->run($o, 'rates_used', [])['rows']);
    }

    public function test_group_reports_need_every_site_and_a_rate(): void
    {
        [$o, $a, $b] = $this->world();
        $this->assertSame('FORBIDDEN', $this->code(fn () => app(FinanceReportService::class)->run($this->user('manager', ['all_sites' => false]), 'company_comparison', [])));
        Currency::create(['code' => 'EUR', 'name' => 'Euro', 'symbol' => 'E', 'minor_units' => 2, 'is_active' => true]);
        app(CompanyService::class)->save($o, null, ['code' => 'EU', 'name' => 'Mensa EU', 'currency' => 'EUR']);
        $this->assertSame('FX_MISSING', $this->code(fn () => app(GroupReportService::class)->run($o, 'rates_used', [])));
    }
}
