<?php

namespace Tests\Feature;

use App\Models\Inspection;
use App\Models\InspectionTemplate;
use App\Services\InspectionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\RotaShift;
use App\Models\Site;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\HrService;
use App\Services\TaskService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Tasks and checklists: templates make the day's tasks for whoever is on the published rota; staff do them, a supervisor checks them. */
class TasksTest extends TestCase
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

    /** @return array{0: User, 1: Site, 2: Employee, 3: Employee, 4: JobTitle, 5: string, 6: User} */
    private function world(): array
    {
        $mgr = $this->user('manager');
        [$site] = $this->site('AAA');
        $cleaner = JobTitle::create(['name' => 'Cleaner']);
        $cook = JobTitle::create(['name' => 'Cook']);
        $hr = app(HrService::class);
        $meUser = $this->user('staff', ['email' => 'tasker@example.com', 'all_sites' => false]);
        $a = $hr->save($mgr, null, ['first_name' => 'Amina', 'last_name' => 'Wanjiru', 'site_id' => $site->id]);
        $a->update(['status' => 'active', 'job_title_id' => $cleaner->id, 'user_id' => $meUser->id]);
        $b = $hr->save($mgr, null, ['first_name' => 'Brian', 'last_name' => 'Otieno', 'site_id' => $site->id]);
        $b->update(['status' => 'active', 'job_title_id' => $cook->id]);
        $date = now()->toDateString();
        foreach ([$a, $b] as $e) {
            RotaShift::create(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $date, 'start_time' => '08:00', 'end_time' => '16:00', 'break_minutes' => 0, 'status' => 'published']);
        }

        return [$mgr, $site, $a, $b, $cleaner, $date, $meUser];
    }

    private function template(User $mgr, Site $site, array $over = []): TaskTemplate
    {
        return app(TaskService::class)->saveTemplate($mgr, null, $over + ['site_id' => $site->id, 'title' => 'Closing checklist', 'kind' => 'checklist', 'days' => [1, 2, 3, 4, 5, 6, 7], 'due_time' => '23:59', 'steps' => "Wipe tables\nMop floor\nEmpty bins"]);
    }

    public function test_a_template_makes_one_task_for_each_person_on_the_rota_in_that_role_and_only_once(): void
    {
        [$mgr, $site, $a, $b, $cleaner, $date] = $this->world();
        $svc = app(TaskService::class);
        $this->template($mgr, $site, ['job_title_id' => $cleaner->id]);
        $r = $svc->generate($date);
        $this->assertSame(1, $r['created']);                                   // the cook is not a cleaner
        $this->assertSame(0, $svc->generate($date)['created']);                // running again adds nothing
        $t = Task::firstOrFail();
        $this->assertSame($a->id, $t->employee_id);
        $this->assertCount(3, $t->steps);
        $this->assertFalse($t->steps[0]['done']);
    }

    public function test_nobody_on_the_rota_means_no_task_and_it_is_reported(): void
    {
        [$mgr, $site, , , , $date] = $this->world();
        RotaShift::query()->update(['status' => 'draft']);                     // an unpublished rota counts for nothing
        $this->template($mgr, $site);
        $r = app(TaskService::class)->generate($date);
        $this->assertSame(['created' => 0, 'nobody' => 1], $r);
    }

    public function test_a_shared_task_is_taken_by_the_first_person_and_not_by_a_person_in_another_role(): void
    {
        [$mgr, $site, $a, $b, $cleaner, $date] = $this->world();
        $svc = app(TaskService::class);
        $this->template($mgr, $site, ['job_title_id' => $cleaner->id, 'assign_mode' => 'pool', 'title' => 'Stock the washrooms', 'kind' => 'task', 'steps' => '']);
        $svc->generate($date);
        $this->assertCount(1, $svc->forEmployee($a, $date));                   // visible to the cleaner
        $this->assertCount(0, $svc->forEmployee($b, $date));                   // not to the cook
        $id = Task::firstOrFail()->id;
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->claim($b, $id)));
        $svc->claim($a, $id);
        $this->assertSame('TAKEN', $this->code(fn () => $svc->claim($a, $id)));
        $this->assertCount(0, collect($svc->forEmployee($b, $date)));
    }

    public function test_the_whole_cycle_tick_submit_send_back_and_close(): void
    {
        [$mgr, $site, $a, , $cleaner, $date] = $this->world();
        $svc = app(TaskService::class);
        $this->template($mgr, $site, ['job_title_id' => $cleaner->id]);
        $svc->generate($date);
        $id = Task::firstOrFail()->id;
        $this->assertSame('STEPS_LEFT', $this->code(fn () => $svc->submit($a, $id, null)));       // every step must be ticked
        foreach ([0, 1, 2] as $i) {
            $svc->tick($a, $id, $i, true);
        }
        $this->assertSame('NOT_FOUND', $this->code(fn () => $svc->tick($a, $id, 9, true)));
        $svc->submit($a, $id, 'Done, the mop is wet');
        $this->assertSame('submitted', Task::find($id)->status);
        $this->assertSame('INVALID', $this->code(fn () => $svc->verify($mgr, Task::find($id), false, '')));   // sending back needs a reason
        $svc->verify($mgr, Task::find($id), false, 'Under the counter is still dirty');
        $t = Task::find($id);
        $this->assertSame('in_progress', $t->status);
        $this->assertSame(1, $t->rework_count);
        $this->assertSame('Under the counter is still dirty', $t->reject_reason);
        $svc->submit($a, $id, null);
        $svc->verify($mgr, Task::find($id), true, null);
        $this->assertSame('verified', Task::find($id)->status);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->verify($mgr, Task::find($id), true, null)));
        $this->assertDatabaseHas('audit_log', ['action' => 'task.verify']);
    }

    public function test_nobody_checks_their_own_work_and_only_task_managers_may_check(): void
    {
        [$mgr, $site, $a, , $cleaner, $date, $meUser] = $this->world();
        $svc = app(TaskService::class);
        $this->template($mgr, $site, ['job_title_id' => $cleaner->id, 'kind' => 'task', 'steps' => '']);
        $svc->generate($date);
        $id = Task::firstOrFail()->id;
        $svc->submit($a, $id, null);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->verify($meUser, Task::find($id), true, null)));
        $a->update(['user_id' => $mgr->id]);                                    // the manager is the one who did the work
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $svc->verify($mgr, Task::find($id), true, null)));
    }

    public function test_one_off_tasks_need_a_person_or_a_role_and_a_task_is_never_someone_elses(): void
    {
        [$mgr, $site, $a, $b, , $date] = $this->world();
        $svc = app(TaskService::class);
        $in = ['site_id' => $site->id, 'title' => 'Deep clean the terrace', 'work_date' => $date, 'due_time' => '17:00'];
        $this->assertSame('INVALID', $this->code(fn () => $svc->createOneOff($mgr, $in)));
        $t = $svc->createOneOff($mgr, $in + ['employee_id' => $a->id]);
        $this->assertSame('NOT_FOUND', $this->code(fn () => $svc->start($b, $t->id)));
        $svc->start($a, $t->id);
        $this->assertSame('in_progress', Task::find($t->id)->status);
    }

    public function test_overdue_work_is_told_to_managers_once_and_counts_against_the_on_time_rate(): void
    {
        [$mgr, $site, $a, , $cleaner, $date] = $this->world();
        $svc = app(TaskService::class);
        $this->template($mgr, $site, ['job_title_id' => $cleaner->id, 'kind' => 'task', 'steps' => '']);
        $svc->generate($date);
        $t = Task::firstOrFail();
        $t->update(['due_at' => now()->subHour()]);
        $this->assertTrue($t->fresh()->isOverdue());
        $this->assertSame('overdue', $t->fresh()->label());
        $this->assertSame(1, $svc->escalateOverdue());
        $this->assertSame(0, $svc->escalateOverdue());                          // told once
        $this->assertDatabaseHas('user_notifications', ['user_id' => $mgr->id, 'kind' => 'task_overdue']);
        $this->assertSame(0, $svc->stats($a->id, $date, $date)['on_time_pct']);
        $svc->submit($a, $t->id, null);                                         // handed in late: still not on time
        $this->assertSame(0, $svc->stats($a->id, $date, $date)['on_time']);
    }

    public function test_the_staff_app_lists_ticks_and_hands_in(): void
    {
        [$mgr, $site, $a, , $cleaner, $date] = $this->world();
        $this->template($mgr, $site, ['job_title_id' => $cleaner->id]);
        app(TaskService::class)->generate($date);
        $tok = $this->postJson('/api/v1/app/auth/login', ['email' => 'tasker@example.com', 'password' => 'correct-horse-battery', 'app' => 'staff'])->assertOk()->json('token');
        $list = $this->withToken($tok)->getJson('/api/v1/app/staff/tasks')->assertOk();
        $this->assertCount(1, $list->json('tasks'));
        $id = $list->json('tasks.0.id');
        $this->withToken($tok)->postJson("/api/v1/app/staff/tasks/$id/submit", [])->assertStatus(422)->assertJsonPath('code', 'STEPS_LEFT');
        foreach ([0, 1, 2] as $i) {
            $this->withToken($tok)->postJson("/api/v1/app/staff/tasks/$id/tick", ['index' => $i, 'done' => true])->assertOk();
        }
        $this->withToken($tok)->postJson("/api/v1/app/staff/tasks/$id/submit", ['note' => 'All done'])->assertOk()->assertJsonPath('task.status', 'submitted');
        $this->assertSame(1, $this->withToken($tok)->getJson('/api/v1/app/staff/home')->json('tasks.total'));
    }

    public function test_the_board_and_templates_pages_open_for_a_manager_and_not_for_staff(): void
    {
        [$mgr, $site] = $this->world();
        $this->template($mgr, $site);
        $this->actingAs($mgr)->get(route('tasks.board'))->assertOk()->assertSee('Tasks');
        $this->actingAs($mgr)->get(route('tasks.templates'))->assertOk()->assertSee('Closing checklist');
        $staff = $this->user('staff');
        $this->actingAs($staff)->get(route('tasks.board'))->assertForbidden();
    }

    public function test_a_checklist_needs_steps_and_a_template_needs_a_day(): void
    {
        [$mgr, $site] = $this->world();
        $svc = app(TaskService::class);
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveTemplate($mgr, null, ['site_id' => $site->id, 'title' => 'X', 'kind' => 'checklist', 'days' => [1], 'due_time' => '10:00', 'steps' => ''])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveTemplate($mgr, null, ['site_id' => $site->id, 'title' => 'X', 'kind' => 'task', 'days' => [], 'due_time' => '10:00'])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveTemplate($mgr, null, ['site_id' => $site->id, 'title' => 'X', 'kind' => 'task', 'days' => [1], 'due_time' => '25:00'])));
    }

    private function form(User $mgr, Site $site, int $mark = 80): InspectionTemplate
    {
        return app(InspectionService::class)->saveTemplate($mgr, null, ['site_id' => $site->id, 'name' => 'Washroom inspection', 'pass_mark' => $mark, 'items' => "Floors clean\nSoap stocked\nNo odour\nBins empty"]);
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->image('p.png', 40, 40);
    }

    public function test_a_task_that_needs_a_photo_cannot_be_handed_in_without_one_and_photos_stay_private(): void
    {
        Storage::fake('local');
        [$mgr, $site, $a, $b, $cleaner, $date] = $this->world();
        $svc = app(TaskService::class);
        $this->template($mgr, $site, ['job_title_id' => $cleaner->id, 'kind' => 'task', 'steps' => '', 'require_photo' => 1]);
        $svc->generate($date);
        $t = Task::firstOrFail();
        $this->assertTrue((bool) $t->require_photo);
        $this->assertSame('PHOTO_NEEDED', $this->code(fn () => $svc->submit($a, $t->id, null)));
        $this->assertSame('PHOTO_INVALID', $this->code(fn () => $svc->addPhoto($a, $t->id, UploadedFile::fake()->create('x.txt', 5, 'text/plain'))));
        $this->assertSame('NOT_FOUND', $this->code(fn () => $svc->addPhoto($b, $t->id, $this->png())));       // not your task
        $p = $svc->addPhoto($a, $t->id, $this->png());
        Storage::disk('local')->assertExists($p->path);
        $svc->submit($a, $t->id, null);
        $this->assertSame('submitted', Task::find($t->id)->status);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->addPhoto($a, $t->id, $this->png())));      // handed in: closed to changes
        $this->actingAs($mgr)->get(route('tasks.photo', $p->id))->assertOk();
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->photoPathForManager($this->user('staff'), $p->id)));
    }

    public function test_photos_can_be_removed_before_hand_in_and_are_limited(): void
    {
        Storage::fake('local');
        [$mgr, $site, $a, , , $date] = $this->world();
        $svc = app(TaskService::class);
        $t = $svc->createOneOff($mgr, ['site_id' => $site->id, 'title' => 'Wash the terrace', 'work_date' => $date, 'due_time' => '17:00', 'employee_id' => $a->id, 'require_photo' => 1]);
        $first = $svc->addPhoto($a, $t->id, $this->png());
        $svc->removePhoto($a, $t->id, $first->id);
        Storage::disk('local')->assertMissing($first->path);
        for ($i = 0; $i < TaskService::MAX_PHOTOS; $i++) {
            $svc->addPhoto($a, $t->id, $this->png());
        }
        $this->assertSame('PHOTO_LIMIT', $this->code(fn () => $svc->addPhoto($a, $t->id, $this->png())));
    }

    public function test_inspection_scores_ignore_not_applicable_and_a_pass_needs_the_pass_mark(): void
    {
        [$mgr, $site, $a] = $this->world();
        $f = $this->form($mgr, $site);
        $svc = app(InspectionService::class);
        $this->assertSame('INVALID', $this->code(fn () => $svc->record($mgr, ['template_id' => $f->id, 'results' => ['pass', 'pass']])));      // every point must be marked
        $i = $svc->record($mgr, ['template_id' => $f->id, 'employee_id' => $a->id, 'results' => ['pass', 'pass', 'pass', 'na']]);
        $this->assertSame(100, $i->score_pct);
        $this->assertTrue($i->passed);
        $j = $svc->record($mgr, ['template_id' => $f->id, 'employee_id' => $a->id, 'results' => ['pass', 'pass', 'fail', 'na']]);
        $this->assertSame(67, $j->score_pct);
        $this->assertFalse($j->passed);
        $k = $svc->record($mgr, ['template_id' => $f->id, 'results' => ['na', 'na', 'na', 'na']]);
        $this->assertNull($k->score_pct);
        $this->assertFalse($k->passed);
    }

    public function test_an_average_is_only_shown_after_three_inspections(): void
    {
        [$mgr, $site, $a] = $this->world();
        $f = $this->form($mgr, $site);
        $svc = app(InspectionService::class);
        $today = now()->toDateString();
        $svc->record($mgr, ['template_id' => $f->id, 'employee_id' => $a->id, 'results' => ['pass', 'pass', 'pass', 'pass']]);
        $svc->record($mgr, ['template_id' => $f->id, 'employee_id' => $a->id, 'results' => ['pass', 'pass', 'pass', 'fail']]);
        $this->assertSame(['count' => 2, 'avg_pct' => null, 'enough' => false], $svc->stats($a->id, $today, $today));
        $svc->record($mgr, ['template_id' => $f->id, 'employee_id' => $a->id, 'results' => ['pass', 'fail', 'fail', 'fail']]);   // 25
        $s = $svc->stats($a->id, $today, $today);
        $this->assertTrue($s['enough']);
        $this->assertSame((int) round((100 + 75 + 25) / 3), $s['avg_pct']);
    }

    public function test_a_picked_task_cannot_be_closed_until_it_passes_and_a_fail_sends_it_back(): void
    {
        [$mgr, $site, $a, , $cleaner, $date] = $this->world();
        $tasks = app(TaskService::class);
        $insp = app(InspectionService::class);
        $f = $this->form($mgr, $site);
        $this->template($mgr, $site, ['job_title_id' => $cleaner->id, 'kind' => 'task', 'steps' => '', 'inspection_template_id' => $f->id, 'inspect_pct' => 100]);
        $tasks->generate($date);
        $t = Task::firstOrFail();
        $tasks->submit($a, $t->id, null);
        $this->assertTrue((bool) Task::find($t->id)->inspect_required);                      // 100% are picked
        $this->assertSame('INSPECTION_NEEDED', $this->code(fn () => $tasks->verify($mgr, Task::find($t->id), true, null)));
        $insp->record($mgr, ['template_id' => $f->id, 'task_id' => $t->id, 'results' => ['pass', 'fail', 'fail', 'fail']]);   // fails
        $back = Task::find($t->id);
        $this->assertSame('in_progress', $back->status);
        $this->assertStringContainsString('Failed inspection (25%', (string) $back->reject_reason);
        $this->assertFalse((bool) $back->inspect_required);
        $tasks->submit($a, $t->id, null);
        $this->assertSame('INSPECTION_NEEDED', $this->code(fn () => $tasks->verify($mgr, Task::find($t->id), true, null)));   // the old inspection does not count
        $insp->record($mgr, ['template_id' => $f->id, 'task_id' => $t->id, 'results' => ['pass', 'pass', 'pass', 'pass']]);
        $this->assertSame('submitted', Task::find($t->id)->status);                           // a pass leaves it waiting to be closed
        $tasks->verify($mgr, Task::find($t->id), true, null);
        $this->assertSame('verified', Task::find($t->id)->status);
    }

    public function test_zero_percent_never_picks_and_nobody_inspects_their_own_work(): void
    {
        [$mgr, $site, $a, , $cleaner, $date] = $this->world();
        $tasks = app(TaskService::class);
        $f = $this->form($mgr, $site);
        $this->template($mgr, $site, ['job_title_id' => $cleaner->id, 'kind' => 'task', 'steps' => '', 'inspection_template_id' => $f->id, 'inspect_pct' => 0]);
        $tasks->generate($date);
        $t = Task::firstOrFail();
        $tasks->submit($a, $t->id, null);
        $this->assertFalse((bool) Task::find($t->id)->inspect_required);
        $a->update(['user_id' => $mgr->id]);
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => app(InspectionService::class)->record($mgr, ['template_id' => $f->id, 'employee_id' => $a->id, 'results' => ['pass', 'pass', 'pass', 'pass']])));
    }

    public function test_a_template_cannot_link_another_sites_inspection_form(): void
    {
        [$mgr, $site] = $this->world();
        [$other] = $this->site('BBB');
        $f = app(InspectionService::class)->saveTemplate($mgr, null, ['site_id' => $other->id, 'name' => 'Other', 'pass_mark' => 80, 'items' => 'One']);
        $this->assertSame('INVALID', $this->code(fn () => $this->template($mgr, $site, ['inspection_template_id' => $f->id, 'inspect_pct' => 10])));
    }

    public function test_the_staff_app_uploads_and_shows_a_photo_and_inspection_pages_open(): void
    {
        Storage::fake('local');
        [$mgr, $site, $a, , $cleaner, $date] = $this->world();
        $this->template($mgr, $site, ['job_title_id' => $cleaner->id, 'kind' => 'task', 'steps' => '', 'require_photo' => 1]);
        app(TaskService::class)->generate($date);
        $tok = $this->postJson('/api/v1/app/auth/login', ['email' => 'tasker@example.com', 'password' => 'correct-horse-battery', 'app' => 'staff'])->assertOk()->json('token');
        $id = $this->withToken($tok)->getJson('/api/v1/app/staff/tasks')->assertOk()->json('tasks.0.id');
        $this->withToken($tok)->postJson("/api/v1/app/staff/tasks/$id/submit", [])->assertStatus(422)->assertJsonPath('code', 'PHOTO_NEEDED');
        $r = $this->withToken($tok)->post("/api/v1/app/staff/tasks/$id/photos", ['photo' => $this->png()], ['Accept' => 'application/json'])->assertOk();
        $pid = $r->json('task.photos.0');
        $this->withToken($tok)->get("/api/v1/app/staff/tasks/$id/photos/$pid")->assertOk();
        $this->withToken($tok)->postJson("/api/v1/app/staff/tasks/$id/submit", [])->assertOk();
        $f = $this->form($mgr, $site);
        $this->actingAs($mgr)->get(route('inspections.templates'))->assertOk()->assertSee('Washroom inspection');
        $this->actingAs($mgr)->get(route('inspections.new', ['template' => $f->id]))->assertOk()->assertSee('Floors clean');
        $this->actingAs($mgr)->get(route('inspections.index'))->assertOk();
        $this->actingAs($mgr)->get(route('tasks.board'))->assertOk()->assertSee('Photo');
    }

    public function test_task_board_renders_list_board_and_timeline(): void
    {
        [$mgr, $site] = $this->world();
        $this->template($mgr, $site);
        foreach (['list', 'board', 'timeline', 'junk'] as $v) {
            $this->actingAs($mgr)->get(route('tasks.board', ['view' => $v]))->assertOk()->assertSee('Timeline')->assertSee('Waiting for you');
        }
    }
}
