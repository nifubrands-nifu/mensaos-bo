<?php

namespace Tests\Feature;

use App\Models\ComplianceKind;
use App\Models\ComplianceNotice;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\RotaShift;
use App\Models\Site;
use App\Models\User;
use App\Services\ComplianceService;
use App\Services\HrService;
use App\Services\RosterService;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** An expired certificate blocks the rota for the roles that need it, with an optional grace period. */
class CertificatesRotaTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function code(callable $f): string
    {
        try {
            $f();
        } catch (ApiError $e) {
            return $e->errorCode;
        } catch (ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }

    /** @return array{0: User, 1: Site, 2: Employee, 3: JobTitle, 4: HrService} a cook at a site, today being 1 June 2027 */
    private function world(): array
    {
        Carbon::setTestNow('2027-06-01 09:00:00');
        $hr = $this->user('hr');
        [$site] = $this->site('AAA');
        $hrs = app(HrService::class);
        $cook = $hrs->saveTitle($hr, null, ['name' => 'Cook']);
        $e = $hrs->save($hr, null, ['first_name' => 'Amina', 'last_name' => 'Wanjiru', 'job_title_id' => $cook->id, 'site_id' => $site->id]);
        $e->update(['status' => 'active']);

        return [$hr, $site, $e, $cook, $hrs];
    }

    private function rule(User $hr, string $code, bool $blocks, int $grace = 0, array $titles = []): ComplianceKind
    {
        return app(ComplianceService::class)->saveRotaRule($hr, ComplianceKind::where('code', $code)->firstOrFail(), ['blocks_rota' => $blocks, 'grace_days' => $grace, 'job_title_ids' => $titles]);
    }

    private function cert(HrService $hrs, User $hr, Employee $e, string $code, string $expires, array $over = [])
    {
        return $hrs->addDocument($hr, $e, ['kind_id' => ComplianceKind::where('code', $code)->value('id'), 'title' => 'Record', 'issued_on' => '2026-01-01', 'expires_on' => $expires] + $over, null);
    }

    private function shift(Site $site, Employee $e, string $date, array $over = []): array
    {
        return $over + ['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $date, 'start_time' => '09:00', 'end_time' => '17:00', 'break_minutes' => 30];
    }

    public function test_nothing_changes_until_a_certificate_is_set_to_block_the_rota(): void
    {
        [$hr, $site, $e] = $this->world();
        $r = app(RosterService::class)->save($hr, null, $this->shift($site, $e, '2027-06-10'));    // food handler is required for all but does not block
        $this->assertSame([], $r['warnings']);
    }

    public function test_a_required_certificate_that_is_missing_blocks_the_shift(): void
    {
        [$hr, $site, $e] = $this->world();
        $this->rule($hr, 'food_handler', true);
        $this->assertSame('INVALID', $this->code(fn () => app(RosterService::class)->save($hr, null, $this->shift($site, $e, '2027-06-10'))));
        $hrs = app(HrService::class);
        $this->cert($hrs, $hr, $e, 'food_handler', '2028-01-01');
        $this->assertSame([], app(RosterService::class)->save($hr, null, $this->shift($site, $e, '2027-06-10'))['warnings']);
    }

    public function test_the_day_worked_decides_and_grace_only_warns(): void
    {
        [$hr, $site, $e, , $hrs] = $this->world();
        $this->rule($hr, 'food_handler', true, 7);
        $this->cert($hrs, $hr, $e, 'food_handler', '2027-06-05');
        $roster = app(RosterService::class);
        $this->assertSame([], $roster->save($hr, null, $this->shift($site, $e, '2027-06-05'))['warnings']);        // the last valid day
        $w = $roster->save($hr, null, $this->shift($site, $e, '2027-06-12'))['warnings'];                         // 7th day of grace
        $this->assertCount(1, $w);
        $this->assertStringContainsString('grace period runs to 12 Jun 2027', $w[0]);
        $this->assertSame('INVALID', $this->code(fn () => $roster->save($hr, null, $this->shift($site, $e, '2027-06-13'))));   // grace is over
    }

    public function test_without_grace_the_day_after_expiry_is_blocked(): void
    {
        [$hr, $site, $e, , $hrs] = $this->world();
        $this->rule($hr, 'food_handler', true, 0);
        $this->cert($hrs, $hr, $e, 'food_handler', '2027-06-05');
        $this->assertSame('INVALID', $this->code(fn () => app(RosterService::class)->save($hr, null, $this->shift($site, $e, '2027-06-06'))));
    }

    public function test_a_renewal_lifts_the_block(): void
    {
        [$hr, $site, $e, , $hrs] = $this->world();
        $this->rule($hr, 'food_handler', true);
        $this->cert($hrs, $hr, $e, 'food_handler', '2027-06-05');
        $roster = app(RosterService::class);
        $this->assertSame('INVALID', $this->code(fn () => $roster->save($hr, null, $this->shift($site, $e, '2027-06-20'))));
        $hrs->addDocument($hr, $e, ['kind_id' => ComplianceKind::where('code', 'food_handler')->value('id'), 'title' => 'Renewed', 'issued_on' => '2027-06-02', 'expires_on' => '2028-06-02'], null);
        $this->assertSame([], $roster->save($hr, null, $this->shift($site, $e, '2027-06-20'))['warnings']);
    }

    public function test_a_certificate_linked_to_job_titles_only_applies_to_those_roles_and_to_the_role_of_the_shift(): void
    {
        [$hr, $site, $cook, $title, $hrs] = $this->world();
        $waiter = $hrs->saveTitle($hr, null, ['name' => 'Waiter']);
        $this->rule($hr, 'medical_test', true, 0, [$title->id]);                     // optional for everyone, but cooks must hold it
        $w = $hrs->save($hr, null, ['first_name' => 'Brian', 'last_name' => 'Otieno', 'job_title_id' => $waiter->id, 'site_id' => $site->id]);
        $w->update(['status' => 'active']);
        $roster = app(RosterService::class);
        $this->assertSame('INVALID', $this->code(fn () => $roster->save($hr, null, $this->shift($site, $cook, '2027-06-10'))));          // a cook, no test
        $this->assertSame([], $roster->save($hr, null, $this->shift($site, $w, '2027-06-10'))['warnings']);                                // a waiter does not need it
        $this->assertSame([], $roster->save($hr, null, $this->shift($site, $cook, '2027-06-11', ['job_title_id' => $waiter->id]))['warnings']);   // the cook covering as a waiter
        $this->assertSame('INVALID', $this->code(fn () => $roster->save($hr, null, $this->shift($site, $w, '2027-06-12', ['job_title_id' => $title->id]))));   // a waiter covering as a cook
    }

    public function test_a_failed_test_blocks_and_a_pending_one_warns(): void
    {
        [$hr, $site, $e, , $hrs] = $this->world();
        $this->rule($hr, 'medical_test', true, 0, [$e->job_title_id]);
        $this->cert($hrs, $hr, $e, 'medical_test', '2027-12-31', ['result' => 'pending']);
        $roster = app(RosterService::class);
        $this->assertCount(1, $roster->save($hr, null, $this->shift($site, $e, '2027-06-10'))['warnings']);
        $this->cert($hrs, $hr, $e, 'medical_test', '2027-12-31', ['result' => 'fail', 'issued_on' => '2027-05-30']);
        $this->assertSame('INVALID', $this->code(fn () => $roster->save($hr, null, $this->shift($site, $e, '2027-06-11'))));
    }

    public function test_publishing_checks_again_so_a_lapse_after_drafting_stops_the_publish(): void
    {
        [$hr, $site, $e, , $hrs] = $this->world();
        $this->rule($hr, 'food_handler', true);
        $d = $this->cert($hrs, $hr, $e, 'food_handler', '2027-12-31');
        $roster = app(RosterService::class);
        $roster->save($hr, null, $this->shift($site, $e, '2027-06-10'));
        $d->update(['expires_on' => '2027-06-05']);                                   // it turns out to have ended earlier
        $this->assertSame('INVALID', $this->code(fn () => $roster->publish($hr, $site->id, '2027-06-07', '2027-06-14')));
        $this->assertSame('draft', RotaShift::firstOrFail()->status);
    }

    public function test_only_those_who_approve_may_change_the_rota_rules(): void
    {
        [$hr] = $this->world();
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->rule($this->user('staff'), 'food_handler', true)));
        $this->assertSame('INVALID', $this->code(fn () => $this->rule($hr, 'food_handler', true, 400)));
        $this->assertSame('INVALID', $this->code(fn () => $this->rule($hr, 'food_handler', true, 0, [99999])));
    }

    public function test_the_daily_run_tells_managers_once_when_a_lapsed_certificate_still_has_shifts_ahead(): void
    {
        [$hr, $site, $e, , $hrs] = $this->world();
        $this->rule($hr, 'food_handler', true, 3);
        $this->cert($hrs, $hr, $e, 'food_handler', '2027-06-20');
        $roster = app(RosterService::class);
        $roster->save($hr, null, $this->shift($site, $e, '2027-06-15'));
        $roster->publish($hr, $site->id, '2027-06-15', '2027-06-15');
        Carbon::setTestNow('2027-06-22 07:30:00');                                    // 2 days past expiry, still in grace
        $svc = app(ComplianceService::class);
        $svc->run();
        $this->assertSame(0, ComplianceNotice::where('kind', 'rota-block')->count());
        RotaShift::create($this->shift($site, $e, '2027-06-25') + ['status' => 'published']);   // already on the published rota
        Carbon::setTestNow('2027-06-24 07:30:00');                                    // grace is over
        $svc->run();
        $n = ComplianceNotice::where('kind', 'rota-block')->count();
        $this->assertGreaterThan(0, $n);
        $svc->run();
        $this->assertSame($n, ComplianceNotice::where('kind', 'rota-block')->count());   // once per record
    }
}
