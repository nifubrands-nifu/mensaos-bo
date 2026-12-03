<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\Site;
use App\Models\Sop;
use App\Models\User;
use App\Services\HrService;
use App\Services\SopService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** SOPs: versions, who must read, acknowledgement that restarts with every new version. */
class SopTest extends TestCase
{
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

    /** @return array{0: User, 1: Site, 2: Employee, 3: Employee, 4: JobTitle, 5: User} a cook (with an app login) and a waiter */
    private function world(): array
    {
        $hr = $this->user('hr');
        [$site] = $this->site('AAA');
        $hrs = app(HrService::class);
        $cook = $hrs->saveTitle($hr, null, ['name' => 'Cook']);
        $waiter = $hrs->saveTitle($hr, null, ['name' => 'Waiter']);
        $login = $this->user('staff', ['email' => 'cook@example.com', 'all_sites' => false]);
        $a = $hrs->save($hr, null, ['first_name' => 'Amina', 'last_name' => 'Wanjiru', 'job_title_id' => $cook->id, 'site_id' => $site->id]);
        $a->update(['status' => 'active', 'user_id' => $login->id]);
        $b = $hrs->save($hr, null, ['first_name' => 'Brian', 'last_name' => 'Otieno', 'job_title_id' => $waiter->id, 'site_id' => $site->id]);
        $b->update(['status' => 'active']);

        return [$hr, $site, $a, $b, $cook, $login];
    }

    private function sop(User $hr, array $in = []): Sop
    {
        return app(SopService::class)->save($hr, null, $in + ['title' => 'Closing the kitchen', 'must_read' => 1]);
    }

    public function test_a_procedure_is_only_visible_to_staff_once_published_and_only_to_those_it_is_for(): void
    {
        [$hr, , $a, $b, $cook] = $this->world();
        $svc = app(SopService::class);
        $sop = $this->sop($hr, ['job_title_ids' => [$cook->id]]);
        $svc->saveDraft($hr, $sop, "# Purpose\nKeep the kitchen safe.\n1. Turn off the gas", 'First version');
        $this->assertCount(0, $svc->forEmployee($a));                                   // a draft is not visible
        $v = $svc->publish($hr, $sop);
        $this->assertSame(1, $v->number);
        $this->assertCount(1, $svc->forEmployee($a));
        $this->assertCount(0, $svc->forEmployee($b));                                   // a waiter does not need the kitchen procedure
        $this->assertSame('NOT_FOUND', $this->code(fn () => $svc->acknowledge($b, $sop->id)));
        $this->assertTrue($svc->forEmployee($a)[0]['required']);
    }

    public function test_an_open_library_entry_is_readable_by_everyone_with_nothing_to_acknowledge(): void
    {
        [$hr, , $a, $b] = $this->world();
        $svc = app(SopService::class);
        $sop = app(SopService::class)->save($hr, null, ['title' => 'Staff handbook', 'must_read' => 0]);
        $svc->saveDraft($hr, $sop, 'Welcome.', null);
        $svc->publish($hr, $sop);
        foreach ([$a, $b] as $e) {
            $row = $svc->forEmployee($e)[0];
            $this->assertFalse($row['required']);
        }
        $this->assertCount(0, $svc->requiredEmployees($sop));
    }

    public function test_a_new_published_version_must_be_acknowledged_again(): void
    {
        [$hr, , $a, , $cook] = $this->world();
        $svc = app(SopService::class);
        $sop = $this->sop($hr, ['job_title_ids' => [$cook->id]]);
        $svc->saveDraft($hr, $sop, 'Version one', null);
        $svc->publish($hr, $sop);
        $this->assertFalse($svc->forEmployee($a)[0]['acknowledged']);
        $this->assertSame(['required' => 1, 'done' => 0], collect($svc->progress($hr, $sop))->only(['required', 'done'])->all());
        $svc->acknowledge($a, $sop->id);
        $svc->acknowledge($a, $sop->id);                                                // twice is harmless
        $this->assertTrue($svc->forEmployee($a)[0]['acknowledged']);
        $this->assertSame(1, $svc->progress($hr, $sop->fresh())['done']);
        $svc->saveDraft($hr, $sop, 'Version two', 'Added the gas check');
        $this->assertTrue($svc->forEmployee($a)[0]['acknowledged']);                    // the draft changes nothing for staff
        $svc->publish($hr, $sop->fresh());
        $row = $svc->forEmployee($a)[0];
        $this->assertSame(2, $row['version']->number);
        $this->assertFalse($row['acknowledged']);                                       // must read the new one
        $this->assertSame('archived', \App\Models\SopVersion::where('sop_id', $sop->id)->where('number', 1)->value('status'));
        $this->assertSame(1, \App\Models\SopVersion::where('sop_id', $sop->id)->where('status', 'published')->count());
        $this->assertSame('Version one', \App\Models\SopVersion::where('sop_id', $sop->id)->where('number', 1)->value('body'));   // old versions are kept
    }

    public function test_publishing_needs_a_draft_and_the_text_must_not_be_empty(): void
    {
        [$hr] = $this->world();
        $svc = app(SopService::class);
        $sop = $this->sop($hr);
        $this->assertSame('NO_DRAFT', $this->code(fn () => $svc->publish($hr, $sop)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveDraft($hr, $sop, '   ', null)));
        $svc->saveDraft($hr, $sop, 'Text', null);
        $svc->saveDraft($hr, $sop, 'Better text', null);                                // the same open draft is changed, not duplicated
        $this->assertSame(1, \App\Models\SopVersion::where('sop_id', $sop->id)->count());
    }

    public function test_only_people_who_manage_hr_may_write_procedures(): void
    {
        [$hr] = $this->world();
        $staff = $this->user('staff');
        $this->assertSame('FORBIDDEN', $this->code(fn () => app(SopService::class)->save($staff, null, ['title' => 'x'])));
        $sop = $this->sop($hr);
        $this->assertSame('FORBIDDEN', $this->code(fn () => app(SopService::class)->saveDraft($staff, $sop, 'x', null)));
        $this->assertSame('INVALID', $this->code(fn () => $this->sop($hr, ['title' => '', 'must_read' => 1])));
        $this->assertSame('INVALID', $this->code(fn () => $this->sop($hr, ['review_months' => 99])));
    }

    public function test_a_review_date_is_set_when_published_and_switching_off_hides_it(): void
    {
        [$hr, , $a] = $this->world();
        $svc = app(SopService::class);
        $sop = app(SopService::class)->save($hr, null, ['title' => 'Fire drill', 'must_read' => 0, 'review_months' => 12]);
        $svc->saveDraft($hr, $sop, 'Go outside.', null);
        $svc->publish($hr, $sop);
        $this->assertSame(now()->addMonths(12)->toDateString(), $sop->fresh()->next_review_on->format('Y-m-d'));
        $svc->setActive($hr, $sop, false);
        $this->assertCount(0, $svc->forEmployee($a));
    }

    public function test_the_staff_app_lists_shows_and_acknowledges(): void
    {
        [$hr, , $a, , $cook] = $this->world();
        $svc = app(SopService::class);
        $sop = $this->sop($hr, ['job_title_ids' => [$cook->id]]);
        $svc->saveDraft($hr, $sop, "# Steps\n1. Turn off the gas", null);
        $svc->publish($hr, $sop);
        $tok = $this->postJson('/api/v1/app/auth/login', ['email' => 'cook@example.com', 'password' => 'correct-horse-battery', 'app' => 'staff'])->assertOk()->json('token');
        $this->assertSame(1, $this->withToken($tok)->getJson('/api/v1/app/staff/home')->json('sops.to_read'));
        $list = $this->withToken($tok)->getJson('/api/v1/app/staff/sops')->assertOk();
        $this->assertTrue($list->json('sops.0.required'));
        $this->withToken($tok)->getJson('/api/v1/app/staff/sops/'.$sop->id)->assertOk()->assertJsonPath('sop.acknowledged', false)->assertSee('Turn off the gas');
        $this->withToken($tok)->postJson('/api/v1/app/staff/sops/'.$sop->id.'/ack', [])->assertOk();
        $this->assertSame(0, $this->withToken($tok)->getJson('/api/v1/app/staff/home')->json('sops.to_read'));
    }

    public function test_the_pages_open_for_hr_and_not_for_staff(): void
    {
        [$hr, , , , $cook] = $this->world();
        $svc = app(SopService::class);
        $sop = $this->sop($hr, ['job_title_ids' => [$cook->id]]);
        $svc->saveDraft($hr, $sop, 'Text of the procedure', null);
        $svc->publish($hr, $sop);
        $this->actingAs($hr)->get(route('sops.index'))->assertOk()->assertSee('Closing the kitchen');
        $this->actingAs($hr)->get(route('sops.create'))->assertOk();
        $this->actingAs($hr)->get(route('sops.edit', $sop))->assertOk()->assertSee('Text of the procedure');
        $this->actingAs($hr)->get(route('sops.show', $sop))->assertOk()->assertSee('Amina');
        $this->actingAs($this->user('staff'))->get(route('sops.index'))->assertForbidden();
        $this->actingAs($hr)->get(route('hr.compliance'))->assertOk()->assertSee('Rota rules');
    }
}
