<?php

namespace Tests\Feature;

use App\Mail\PayslipMail;
use App\Models\AccountEntry;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Setting;
use App\Models\StatutoryRate;
use App\Services\FinanceService;
use App\Services\HrService;
use App\Services\PayrollService;
use App\Services\StatutoryRateService;
use App\Support\ApiError;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 13c: dated statutory rate tables, pay profiles, payroll runs, payslips by email. Figures are made-up test numbers. */
class PayrollTest extends TestCase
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

    private function addRates($by, $approver, string $from = '2020-01-01'): void
    {
        $svc = app(StatutoryRateService::class);
        $in = [
            'paye' => ['bands' => "1000000,10\n,20", 'personal_relief' => 0, 'insurance_relief_rate_pct' => 0, 'insurance_relief_cap' => 0],
            'nssf' => ['employee_rate_pct' => 6, 'employer_rate_pct' => 6],
            'shif' => ['rate_pct' => 2.75, 'min_amount' => 0],
            'housing_levy' => ['employee_rate_pct' => 1.5, 'employer_rate_pct' => 1.5],
        ];
        foreach ($in as $kind => $f) {
            $svc->approve($approver, $svc->save($by, null, $kind, $from, $f, 'Test notice'));
        }
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\User, 2: Employee, 3: string} */
    private function world(bool $rates = true): array
    {
        Setting::put('require_second_approver', true);
        $prep = $this->user('payroll');
        $boss = $this->user('owner');
        [$site] = $this->site('AAA', 'Africa/Nairobi');
        $hr = app(HrService::class);
        $title = $hr->saveTitle($boss, null, ['name' => 'Cook']);
        $e = $hr->save($boss, null, ['first_name' => 'Amina', 'last_name' => 'Otieno', 'email' => 'amina@example.com', 'job_title_id' => $title->id, 'site_id' => $site->id, 'start_date' => now()->subMonths(4)->startOfMonth()->toDateString()]);
        $hr->act($boss, $e, 'activate');
        $rates && $this->addRates($prep, $boss);
        $month = now()->subMonthNoOverflow()->startOfMonth()->toDateString();

        return [$prep, $boss, $e->refresh(), $month];
    }

    private function profile($by, Employee $e, string $from, string $base = '10000'): void
    {
        app(PayrollService::class)->setProfile($by, $e, ['effective_from' => $from, 'pay_type' => 'monthly', 'base' => $base, 'currency' => 'KES']);
    }

    public function test_rates_need_a_source_and_a_second_approver_and_never_change_once_approved(): void
    {
        Setting::put('require_second_approver', true);
        $prep = $this->user('payroll');
        $boss = $this->user('owner');
        $svc = app(StatutoryRateService::class);
        $f = ['rate_pct' => 2.75, 'min_amount' => 0];
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($prep, null, 'shif', '2026-01-01', $f, '  ')));
        $r = $svc->save($prep, null, 'shif', '2026-01-01', $f, 'Notice 1');
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->approve($prep, $r)));   // a preparer has no approve right at all
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->approve($this->user('viewer'), $r)));
        $this->assertNull($svc->resolve('shif', '2026-06-01'));   // a draft counts for nothing
        $svc->approve($boss, $r);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->save($prep, $r->refresh(), 'shif', '2026-01-01', $f, 'Edited')));
        $new = $svc->save($prep, null, 'shif', '2026-07-01', ['rate_pct' => 3, 'min_amount' => 0], 'Notice 2');
        $svc->approve($boss, $new);
        $this->assertSame($r->id, $svc->resolve('shif', '2026-06-30')->id);   // the older version still applies before the new date
        $this->assertSame($new->id, $svc->resolve('shif', '2026-07-01')->id);
    }

    public function test_a_run_will_not_calculate_without_approved_rates(): void
    {
        [$prep, , $e, $month] = $this->world(false);
        $this->profile($prep, $e, '2020-01-01');
        $run = app(PayrollService::class)->createRun($prep, $month);
        $this->assertSame('RATES_MISSING', $this->code(fn () => app(PayrollService::class)->calculate($prep, $run)));
        $this->assertSame('draft', $run->refresh()->status);
    }

    public function test_calculation_approval_payment_and_void(): void
    {
        [$prep, $boss, $e, $month] = $this->world();
        $svc = app(PayrollService::class);
        $this->profile($prep, $e, '2020-01-01');
        $run = $svc->createRun($prep, $month);
        $this->assertSame('INVALID', $this->code(fn () => $svc->createRun($prep, $month)));   // one run per month
        $svc->calculate($prep, $run);
        $run->refresh();
        $slip = Payslip::where('payroll_run_id', $run->id)->firstOrFail();
        $this->assertSame(1000000, $slip->gross_cents);
        $this->assertSame(100000, $slip->paye_cents);
        $this->assertSame(60000, $slip->nssf_employee_cents);
        $this->assertSame(27500, $slip->shif_cents);
        $this->assertSame(15000, $slip->housing_employee_cents);
        $this->assertSame(797500, $slip->net_cents);
        $this->assertSame(797500, $run->net_cents);
        $this->assertSame(1000000 + 60000 + 15000, $run->employer_cost_cents);
        $this->assertSame('Test notice', $slip->snapshot['rates'][0]['source']);

        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->act($prep, $run, 'approve')));   // the preparer has no approve right
        $svc->act($boss, $run, 'approve');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->calculate($prep, $run)));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($boss, $run, 'approve')));
        $this->assertNotNull(Setting::get('attendance_locked_until'));

        $fin = app(FinanceService::class);
        $poor = $fin->saveAccount($boss, null, ['name' => 'Poor', 'kind' => 'bank', 'currency' => 'KES', 'opening' => '10', 'is_active' => '1']);
        $usd = $fin->saveAccount($boss, null, ['name' => 'Dollars', 'kind' => 'bank', 'currency' => 'USD', 'opening' => '99999', 'is_active' => '1']);
        $bank = $fin->saveAccount($boss, null, ['name' => 'Bank', 'kind' => 'bank', 'currency' => 'KES', 'opening' => '50000', 'is_active' => '1']);
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->act($boss, $run, 'pay', null, $poor->id)));
        $this->assertSame('CURRENCY_MISMATCH', $this->code(fn () => $svc->act($boss, $run, 'pay', null, $usd->id)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->act($prep, $run, 'pay', null, $bank->id)));
        $svc->act($boss, $run, 'pay', null, $bank->id, 'RTGS-1');
        $this->assertSame('paid', $run->refresh()->status);
        $this->assertSame(5000000 - 797500, $bank->refresh()->balanceCents());
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($boss, $run, 'pay', null, $bank->id)));   // never paid twice

        $this->assertSame('INVALID', $this->code(fn () => $svc->act($boss, $run, 'void', '')));
        $svc->act($boss, $run, 'void', 'Wrong month');
        $this->assertSame('voided', $run->refresh()->status);
        $this->assertSame(5000000, $bank->refresh()->balanceCents());
        $this->assertSame(2, AccountEntry::where('ref_type', 'payroll_run')->where('ref_id', $run->id)->count());
        $this->assertSame('OK', $this->code(fn () => $svc->createRun($prep, $month)));   // a voided month can be run again
    }

    public function test_missing_profile_blocks_approval_and_adjustments_reset_the_run(): void
    {
        [$prep, $boss, $e, $month] = $this->world();
        $svc = app(PayrollService::class);
        $run = $svc->createRun($prep, $month);
        $svc->calculate($prep, $run);
        $this->assertNotEmpty($run->refresh()->issues);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($boss, $run, 'approve')));
        $this->profile($prep, $e, '2020-01-01');
        $svc->calculate($prep, $run);
        $this->assertNull($run->refresh()->issues);
        $svc->addAdjustment($prep, $run, $e->id, 'deduction', 'Advance', '1000', false, 'Salary advance');
        $this->assertSame('draft', $run->refresh()->status);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($boss, $run, 'approve')));   // must calculate again
        $svc->calculate($prep, $run);
        $this->assertSame(797500 - 100000, Payslip::where('payroll_run_id', $run->id)->value('net_cents'));
    }

    public function test_pay_profile_cannot_be_back_dated_into_an_approved_period(): void
    {
        [$prep, $boss, $e, $month] = $this->world();
        $svc = app(PayrollService::class);
        $this->profile($prep, $e, '2020-01-01');
        $run = $svc->createRun($prep, $month);
        $svc->calculate($prep, $run);
        $svc->act($boss, $run, 'approve');
        $this->assertSame('LOCKED', $this->code(fn () => $this->profile($prep, $e, $month, '99999')));
        $this->assertSame('OK', $this->code(fn () => $this->profile($prep, $e, now()->startOfMonth()->toDateString(), '12000')));
    }

    public function test_a_part_month_is_prorated(): void
    {
        [$prep, , $e, $month] = $this->world();
        $e->update(['start_date' => \Illuminate\Support\Carbon::parse($month)->addDays(14)->toDateString()]);
        $this->profile($prep, $e, '2020-01-01');
        $svc = app(PayrollService::class);
        $run = $svc->createRun($prep, $month);
        $svc->calculate($prep, $run);
        $gross = Payslip::where('payroll_run_id', $run->id)->value('gross_cents');
        $this->assertGreaterThan(0, $gross);
        $this->assertLessThan(1000000, $gross);
    }

    public function test_unfinished_month_and_unauthorized_users_are_refused(): void
    {
        [$prep, , , $month] = $this->world();
        $svc = app(PayrollService::class);
        $this->assertSame('INVALID', $this->code(fn () => $svc->createRun($prep, now()->startOfMonth()->toDateString())));
        $this->assertSame('INVALID', $this->code(fn () => $svc->createRun($prep, now()->subMonthNoOverflow()->startOfMonth()->addDay()->toDateString())));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->createRun($this->user('manager'), $month)));
        [$site] = $this->site('BBB');
        $scoped = $this->user('payroll', ['all_sites' => false]);
        $scoped->sites()->attach($site->id);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->createRun($scoped, $month)));
        $this->actingAs($this->user('manager'))->get(route('payroll.index'))->assertForbidden();
        $this->actingAs($scoped)->get(route('payroll.index'))->assertForbidden();
    }

    public function test_payslips_are_emailed_once_and_failures_are_kept(): void
    {
        Mail::fake();
        [$prep, $boss, $e, $month] = $this->world();
        $none = app(HrService::class)->save($boss, null, ['first_name' => 'No', 'job_title_id' => $e->job_title_id, 'last_name' => 'Mail', 'site_id' => \App\Models\Site::value('id'), 'start_date' => now()->subMonths(4)->toDateString()]);
        app(HrService::class)->act($boss, $none, 'activate');
        $this->profile($prep, $e, '2020-01-01');
        $this->profile($prep, $none, '2020-01-01', '5000');
        $svc = app(PayrollService::class);
        $run = $svc->createRun($prep, $month);
        $svc->calculate($prep, $run);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->sendPayslips($prep, $run)));   // not approved yet
        $svc->act($boss, $run, 'approve');
        $o = $svc->sendPayslips($prep, $run);
        $this->assertSame(['sent' => 1, 'failed' => 0, 'no_email' => 1], array_intersect_key($o, ['sent' => 1, 'failed' => 1, 'no_email' => 1]));
        Mail::assertSent(PayslipMail::class, fn ($m) => $m->hasTo('amina@example.com'));
        Mail::assertSent(PayslipMail::class, 1);
        $svc->sendPayslips($prep, $run);   // nothing left to send
        Mail::assertSent(PayslipMail::class, 1);
        $svc->sendPayslips($prep, $run, null, true);   // an explicit resend goes again
        Mail::assertSent(PayslipMail::class, 2);
        $this->assertSame('sent', Payslip::where('employee_id', $e->id)->value('email_status'));
        $this->assertSame('no_email', Payslip::where('employee_id', $none->id)->value('email_status'));
        $html = (new PayslipMail(Payslip::where('employee_id', $e->id)->first(), $run))->render();
        $this->assertStringContainsString('Net pay', $html);
    }

    public function test_pages_render_and_register_exports(): void
    {
        [$prep, $boss, $e, $month] = $this->world();
        $this->profile($prep, $e, '2020-01-01');
        $svc = app(PayrollService::class);
        $run = $svc->createRun($prep, $month);
        $svc->calculate($prep, $run);
        $svc->act($boss, $run, 'approve');
        $slip = Payslip::first();
        foreach (['payroll.index', 'payroll.rates', 'payroll.people', 'payroll.components'] as $r) {
            $this->actingAs($prep)->get(route($r))->assertOk();
        }
        $this->actingAs($prep)->get(route('payroll.show', $run))->assertOk()->assertSee($run->number);
        $this->actingAs($prep)->get(route('payroll.slip', $slip))->assertOk()->assertSee('Net pay');
        $this->actingAs($prep)->get(route('payroll.employee', $e))->assertOk();
        $csv = $this->actingAs($prep)->get(route('payroll.register', $run))->assertOk()->getContent();
        $this->assertStringContainsString('7975.00', $csv);
        $this->assertSame(4, StatutoryRate::count());
    }
}
