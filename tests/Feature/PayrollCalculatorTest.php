<?php

namespace Tests\Feature;

use App\Services\PayrollCalculator;
use PHPUnit\Framework\TestCase;

/** The pure maths. The figures below are made-up test numbers, not statutory rates. */
class PayrollCalculatorTest extends TestCase
{
    private function rates(array $over = []): array
    {
        return array_replace_recursive([
            'paye' => ['bands' => [['up_to_cents' => 1000000, 'rate_pct' => 10], ['up_to_cents' => null, 'rate_pct' => 20]], 'personal_relief_cents' => 0, 'insurance_relief_rate_pct' => 0, 'insurance_relief_cap_cents' => 0, 'deduct_nssf' => false, 'deduct_shif' => false, 'deduct_housing_levy' => false],
            'nssf' => ['employee_rate_pct' => 0, 'employer_rate_pct' => 0, 'upper_limit_cents' => null],
            'shif' => ['rate_pct' => 0, 'min_cents' => 0, 'max_cents' => null],
            'housing_levy' => ['employee_rate_pct' => 0, 'employer_rate_pct' => 0, 'cap_cents' => null],
        ], $over);
    }

    private function h_run(array $c, array $rates): array
    {
        return PayrollCalculator::compute($c + ['taxable_cents' => 0, 'nontaxable_cents' => 0, 'other_deductions_cents' => 0, 'pays_paye' => true, 'pays_nssf' => true, 'pays_shif' => true, 'pays_housing' => true, 'personal_relief' => true, 'insurance_premium_cents' => 0, 'rates' => $rates]);
    }

    public function test_banded_tax_is_progressive(): void
    {
        $b = [['up_to_cents' => 1000000, 'rate_pct' => 10], ['up_to_cents' => null, 'rate_pct' => 20]];
        $this->assertSame(0, PayrollCalculator::bandedTax(0, $b));
        $this->assertSame(50000, PayrollCalculator::bandedTax(500000, $b));
        $this->assertSame(100000, PayrollCalculator::bandedTax(1000000, $b));
        $this->assertSame(200000, PayrollCalculator::bandedTax(1500000, $b));
    }

    public function test_net_pay_adds_up(): void
    {
        $r = $this->h_run(['taxable_cents' => 1000000, 'nontaxable_cents' => 20000, 'other_deductions_cents' => 5000], $this->rates([
            'nssf' => ['employee_rate_pct' => 6, 'employer_rate_pct' => 6], 'shif' => ['rate_pct' => 2.75], 'housing_levy' => ['employee_rate_pct' => 1.5, 'employer_rate_pct' => 1.5]]));
        $this->assertSame(1020000, $r['gross_cents']);
        $this->assertSame(60000, $r['nssf_employee_cents']);
        $this->assertSame(60000, $r['nssf_employer_cents']);
        $this->assertSame(27500, $r['shif_cents']);
        $this->assertSame(15000, $r['housing_employee_cents']);
        $this->assertSame(100000, $r['paye_cents']);
        $this->assertSame(1020000 - 100000 - 60000 - 27500 - 15000 - 5000, $r['net_cents']);
    }

    public function test_deductible_contributions_lower_the_taxed_amount(): void
    {
        $r = $this->h_run(['taxable_cents' => 1000000], $this->rates(['paye' => ['deduct_nssf' => true], 'nssf' => ['employee_rate_pct' => 10]]));
        $this->assertSame(900000, $r['taxable_after_cents']);
        $this->assertSame(90000, $r['paye_cents']);
    }

    public function test_relief_never_takes_tax_below_zero(): void
    {
        $r = $this->h_run(['taxable_cents' => 100000], $this->rates(['paye' => ['personal_relief_cents' => 500000]]));
        $this->assertSame(0, $r['paye_cents']);
    }

    public function test_flags_switch_deductions_off_and_ceilings_apply(): void
    {
        $rates = $this->rates(['nssf' => ['employee_rate_pct' => 6, 'employer_rate_pct' => 6, 'upper_limit_cents' => 500000], 'shif' => ['rate_pct' => 2.75, 'min_cents' => 30000, 'max_cents' => 40000]]);
        $r = $this->h_run(['taxable_cents' => 1000000], $rates);
        $this->assertSame(30000, $r['nssf_employee_cents']);   // 6% of the 5,000.00 ceiling
        $this->assertSame(30000, $r['nssf_employer_cents']);
        $this->assertSame(30000, $r['shif_cents']);   // 2.75% is 27,500: raised to the minimum
        $off = $this->h_run(['taxable_cents' => 1000000, 'pays_nssf' => false, 'pays_shif' => false, 'pays_paye' => false], $rates);
        $this->assertSame([0, 0, 0], [$off['nssf_employee_cents'], $off['shif_cents'], $off['paye_cents']]);
    }
}
