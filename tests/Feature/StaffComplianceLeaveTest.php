<?php

namespace Tests\Feature;

use App\Mail\StaffNoticeMail;
use App\Models\ComplianceKind;
use App\Models\ComplianceNotice;
use App\Models\Employee;
use App\Models\LeaveEvent;
use App\Models\LeaveRequest;
use App\Services\ComplianceService;
use App\Services\HrService;
use App\Services\LeaveService;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Staff health certificates and tests with expiry notices, and the leave path from request to decision. */
class StaffComplianceLeaveTest extends TestCase
{
    private function world(): array
    {
        $hr = $this->user('hr');
        $mgr = $this->user('manager');
        [$site] = $this->site('AAA');
        $hrs = app(HrService::class);
        $title = $hrs->saveTitle($mgr, null, ['name' => 'Cook']);
        $mk = fn (string $first, ?string $email = null) => tap($hrs->save($mgr, null, ['first_name' => $first, 'last_name' => 'Test', 'job_title_id' => $title->id, 'site_id' => $site->id]), function (Employee $e) use ($email) {
            $e->update(['status' => 'active', 'email' => $email]);
        });

        return [$hr, $mgr, $mk, $hrs];
    }

    private function doc(HrService $hrs, $by, Employee $e, string $kind, string $issued, ?string $expires = null, array $over = [])
    {
        return $hrs->addDocument($by, $e, ['kind_id' => ComplianceKind::where('code', $kind)->value('id'), 'title' => 'Record', 'issued_on' => $issued, 'expires_on' => $expires] + $over, null);
    }

    public function test_expiry_is_suggested_from_the_issue_date_and_states_follow_the_dates(): void
    {
        Carbon::setTestNow('2027-06-01 09:00:00');
        [$hr, , $mk, $hrs] = $this->world();
        $e = $mk('Amina');
        $svc = app(ComplianceService::class);

        $d = $this->doc($hrs, $hr, $e, 'health_cert', '2027-01-01');
        $this->assertSame('2028-01-01', $d->expires_on->format('Y-m-d'));                  // 365 days from issue
        $cells = collect($svc->cells($e))->keyBy(fn ($c) => $c['kind']->code);
        $this->assertSame('valid', $cells['health_cert']['state']);
        $this->assertSame('missing', $cells['food_handler']['state']);                      // required, none held
        $this->assertSame('none', $cells['medical_test']['state']);                         // optional, none held

        $this->doc($hrs, $hr, $e, 'food_handler', '2026-06-20', '2027-06-20');             // 19 days left, inside the 30-day window
        $this->doc($hrs, $hr, $e, 'medical_test', '2026-01-01', '2026-12-31', ['result' => 'pass']);
        $cells = collect($svc->cells($e))->keyBy(fn ($c) => $c['kind']->code);
        $this->assertSame('expiring', $cells['food_handler']['state']);
        $this->assertSame('expired', $cells['medical_test']['state']);
        $this->assertSame('expired', $svc->overall([$e->id])[$e->id]);                       // the worst state wins

        $this->doc($hrs, $hr, $e, 'medical_test', '2027-05-30', '2027-11-30', ['result' => 'fail']);
        $this->assertSame('failed', collect($svc->cells($e))->keyBy(fn ($c) => $c['kind']->code)['medical_test']['state']);

        $this->assertSame('INVALID', $this->code(fn () => $this->doc($hrs, $hr, $e, 'medical_test', '2027-05-30', null, ['result' => 'maybe'])));
        Carbon::setTestNow();
    }

    public function test_notices_go_out_once_per_threshold_and_a_renewal_stops_them(): void
    {
        Mail::fake();
        [$hr, , $mk, $hrs] = $this->world();
        $e = $mk('Brian', 'brian@example.com');
        $svc = app(ComplianceService::class);
        $this->doc($hrs, $hr, $e, 'health_cert', '2027-01-01', '2027-06-30');
        $this->doc($hrs, $hr, $e, 'food_handler', '2027-01-01', '2028-01-01');

        $this->assertSame(0, $svc->run(Carbon::parse('2027-05-01')));                         // 60 days out: nothing yet
        $first = $svc->run(Carbon::parse('2027-06-10'));                                      // 20 days: the d30 notice
        $this->assertGreaterThanOrEqual(2, $first);                                           // one in-app for the HR user and one email to the employee
        $this->assertSame(0, $svc->run(Carbon::parse('2027-06-11')));                         // the same day-band is never repeated
        Mail::assertSent(StaffNoticeMail::class, fn ($m) => $m->hasTo('brian@example.com'));
        $this->assertGreaterThan(0, DB::table('user_notifications')->where('user_id', $hr->id)->where('kind', 'compliance')->count());

        $this->assertGreaterThan(0, $svc->run(Carbon::parse('2027-06-25')));                  // 5 days: the d7 notice
        $this->assertGreaterThan(0, $svc->run(Carbon::parse('2027-07-02')));                  // expired
        $this->assertSame(0, $svc->run(Carbon::parse('2027-07-03')));
        $this->assertTrue(ComplianceNotice::where('kind', 'expired')->exists());

        $this->doc($hrs, $hr, $e, 'health_cert', '2027-07-03');                               // renewed: the old record no longer counts
        $before = ComplianceNotice::count();
        $svc->run(Carbon::parse('2027-07-04'));
        $this->assertSame($before, ComplianceNotice::count());
    }

    public function test_only_people_with_document_permission_and_site_access_see_or_change_things(): void
    {
        [$hr, $mgr, $mk, $hrs] = $this->world();
        $svc = app(ComplianceService::class);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->matrix($this->user('viewer'))));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->saveKind($mgr, null, ['code' => 'x1', 'name' => 'X'])));
        $k = $svc->saveKind($hr, null, ['code' => 'typhoid', 'name' => 'Typhoid test', 'doc_type' => 'test', 'validity_days' => '180', 'is_required' => '1']);
        $this->assertTrue($k->is_required);
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveKind($hr, null, ['code' => 'typhoid', 'name' => 'Again'])));    // duplicate code
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveKind($hr, null, ['code' => 'bad code', 'name' => 'Bad'])));
        $mk('Carol');
        $this->assertSame(1, $svc->matrix($hr)['counts']['missing']);                         // required kinds with no record
    }

    public function test_leave_runs_from_request_through_recommendation_to_approval_with_a_trail(): void
    {
        Mail::fake();
        [$hr, $mgr, $mk, $hrs] = $this->world();
        $leave = app(LeaveService::class);
        $e = $mk('Dan', 'dan@example.com');
        $cover = $mk('Eve');
        $t = $leave->saveType($hr, null, ['code' => 'ANNUAL', 'name' => 'Annual', 'annual_days' => 10]);
        $leave->grantAnnual($hr, (int) now()->format('Y'));
        $mon = now()->next('Monday')->toDateString();
        $tue = now()->next('Monday')->addDay()->toDateString();

        $this->assertSame('INVALID', $this->code(fn () => $leave->request($mgr, $e, $t->id, $mon, $tue, false, null, $e->id)));      // cannot cover yourself
        $r = $leave->request($mgr, $e, $t->id, $mon, $tue, false, 'Family event', $cover->id);
        $this->assertSame($cover->id, $r->cover_employee_id);

        $rec = $leave->recommend($mgr, $r, 'Quiet week, fine by me');
        $this->assertNotNull($rec->recommended_at);
        $this->assertSame('BAD_STATE', $this->code(fn () => $leave->recommend($mgr, $r)));                                         // only once
        $this->assertSame('requested', $rec->status);

        $done = $leave->act($hr, $r, 'approve');
        $this->assertSame('approved', $done->status);
        $this->assertSame(['requested', 'recommended', 'approved'], LeaveEvent::where('leave_request_id', $r->id)->orderBy('id')->pluck('kind')->all());
        Mail::assertSent(StaffNoticeMail::class, fn ($m) => $m->hasTo('dan@example.com'));

        $fay = $mk('Fay');
        $gus = $mk('Gus');
        $leave->grantAnnual($hr, (int) now()->format('Y'));                    // the two new people get their days
        $this->assertSame('INVALID', $this->code(fn () => $leave->request($mgr, $fay, $t->id, $mon, $mon, false, null, $cover->id) && $leave->request($mgr, $gus, $t->id, $mon, $mon, false, null, $e->id)));   // Dan is on leave, cannot cover
    }

    public function test_approval_can_require_a_recommendation_and_clashes_show_the_department(): void
    {
        [$hr, $mgr, $mk, $hrs] = $this->world();
        $leave = app(LeaveService::class);
        $dept = $hrs->saveDepartment($mgr, null, ['name' => 'Kitchen']);
        $a = $mk('Hal');
        $b = $mk('Ida');
        $a->update(['department_id' => $dept->id]);
        $b->update(['department_id' => $dept->id]);
        $t = $leave->saveType($hr, null, ['code' => 'ANNUAL', 'name' => 'Annual', 'annual_days' => 10]);
        $leave->grantAnnual($hr, (int) now()->format('Y'));
        $mon = now()->next('Monday')->toDateString();
        $r1 = $leave->request($mgr, $a, $t->id, $mon, $mon, false, null);
        $r2 = $leave->request($mgr, $b, $t->id, $mon, $mon, false, null);
        $this->assertSame([$r2->id], $leave->clashes($r1)->pluck('id')->all());

        config(['backoffice.hr.leave_require_recommendation' => true]);
        $this->assertSame('NOT_RECOMMENDED', $this->code(fn () => $leave->act($hr, $r1, 'approve')));
        $leave->recommend($mgr, $r1);
        $this->assertSame('approved', $leave->act($hr, $r1, 'approve')->status);
        $this->assertCount(2, $leave->month($hr, substr($mon, 0, 7)) ->whereIn('id', [$r1->id, $r2->id]));
    }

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
}
