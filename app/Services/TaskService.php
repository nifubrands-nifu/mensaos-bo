<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\RotaShift;
use App\Models\Site;
use App\Models\Task;
use App\Models\TaskPhoto;
use App\Models\TaskTemplate;
use App\Models\Inspection;
use App\Models\InspectionTemplate;
use App\Models\User;
use App\Services\Push\Notifier;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tasks and checklists. A template says what must be done at a site, on which days, by when and by whom (everyone on the rota in a role, or one
 * pool task the first person takes). Each day the templates turn into tasks for whoever is on the published rota. Staff work a task, tick the steps and submit it;
 * a supervisor checks it and either closes it or sends it back with a reason. Late work is reported to managers once.
 */
class TaskService
{
    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u, int $siteId): void
    {
        if (! $u->allows('tasks.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if (! $u->canSeeSite($siteId)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
    }

    private function time(mixed $v, string $field): string
    {
        $v = trim((string) $v);
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
            $this->fail($field, 'Use a time like 14:30.');
        }

        return $v;
    }

    /** @return list<string> */
    private function steps(mixed $raw): array
    {
        $lines = is_array($raw) ? $raw : preg_split('/\R/', (string) $raw);
        $out = collect($lines)->map(fn ($l) => mb_substr(trim((string) $l), 0, 160))->filter()->values();
        if ($out->count() > 40) {
            $this->fail('steps', 'At most 40 steps.');
        }

        return $out->all();
    }

    // ------------------------------------------------------------ templates

    /** @param array<string, mixed> $in */
    public function saveTemplate(User $by, ?TaskTemplate $tpl, array $in): TaskTemplate
    {
        $site = Site::find((int) ($in['site_id'] ?? 0)) ?? $this->fail('site_id', 'Choose a site.');
        $this->need($by, $site->id);
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 120) {
            $this->fail('title', 'Give it a name (up to 120 characters), for example Closing checklist.');
        }
        $steps = $this->steps($in['steps'] ?? '');
        $kind = ($in['kind'] ?? 'checklist') === 'task' ? 'task' : 'checklist';
        if ($kind === 'checklist' && ! $steps) {
            $this->fail('steps', 'A checklist needs at least one step, one per line.');
        }
        $days = collect((array) ($in['days'] ?? []))->map(fn ($d) => (int) $d)->filter(fn ($d) => $d >= 1 && $d <= 7)->unique()->sort()->values();
        if ($days->isEmpty()) {
            $this->fail('days', 'Choose at least one day.');
        }
        $jt = ($in['job_title_id'] ?? '') === '' ? null : (int) $in['job_title_id'];
        if ($jt && ! DB::table('job_titles')->where('id', $jt)->exists()) {
            $this->fail('job_title_id', 'Choose a job title from the list.');
        }
        $est = ($in['estimated_minutes'] ?? '') === '' ? null : (int) $in['estimated_minutes'];
        if ($est !== null && ($est < 1 || $est > 600)) {
            $this->fail('estimated_minutes', 'Between 1 and 600 minutes, or leave it blank.');
        }
        $insp = ($in['inspection_template_id'] ?? '') === '' ? null : (int) $in['inspection_template_id'];
        if ($insp && ! InspectionTemplate::where('id', $insp)->where('site_id', $site->id)->where('is_active', true)->exists()) {
            $this->fail('inspection_template_id', 'Choose one of this site\'s active inspection forms, or leave it blank.');
        }
        $pct = (int) ($in['inspect_pct'] ?? 0);
        if ($pct < 0 || $pct > 100) {
            $this->fail('inspect_pct', 'Between 0 and 100 percent.');
        }
        $data = ['require_photo' => ! empty($in['require_photo']), 'inspection_template_id' => $insp, 'inspect_pct' => $insp ? $pct : 0, 'site_id' => $site->id, 'title' => $title, 'kind' => $kind, 'job_title_id' => $jt, 'assign_mode' => ($in['assign_mode'] ?? 'each') === 'pool' ? 'pool' : 'each',
            'days' => $days->implode(','), 'due_time' => $this->time($in['due_time'] ?? '', 'due_time'), 'priority' => (int) ($in['priority'] ?? 1) === 2 ? 2 : 1, 'estimated_minutes' => $est,
            'instructions' => ($in['instructions'] ?? '') === '' ? null : mb_substr(trim((string) $in['instructions']), 0, 2000), 'steps' => $steps ?: null];
        if ($tpl && $tpl->site_id !== $site->id) {
            $this->need($by, $tpl->site_id);
        }

        return DB::transaction(function () use ($by, $tpl, $data, $site) {
            $before = $tpl?->toArray();
            $tpl = $tpl ? tap($tpl)->update($data) : TaskTemplate::create($data + ['created_by' => $by->id, 'is_active' => true]);
            Audit::record($before ? 'task.template.update' : 'task.template.create', 'task_template', $tpl->id, $before, $data, null, $site->id);

            return $tpl;
        });
    }

    public function setActive(User $by, TaskTemplate $tpl, bool $on): void
    {
        $this->need($by, $tpl->site_id);
        $tpl->update(['is_active' => $on]);
        Audit::record($on ? 'task.template.on' : 'task.template.off', 'task_template', $tpl->id, null, null, null, $tpl->site_id);
    }

    public function deleteTemplate(User $by, TaskTemplate $tpl): void
    {
        $this->need($by, $tpl->site_id);
        Audit::record('task.template.delete', 'task_template', $tpl->id, $tpl->toArray(), null, null, $tpl->site_id);
        $tpl->delete();                      // tasks already made from it stay (their template link is cleared)
    }

    // ------------------------------------------------------------ making tasks

    private function dueAt(Site $site, string $date, string $time): Carbon
    {
        return Carbon::parse($date.' '.$time, $site->timezone ?: 'UTC')->utc();
    }

    /** @return list<array{text: string, done: bool, at: null}> */
    private function stepRows(?array $steps): array
    {
        return array_map(fn ($t) => ['text' => (string) $t, 'done' => false, 'at' => null], $steps ?? []);
    }

    /**
     * Make the day's tasks from the templates for one site (or all). Safe to run again: a task is made once per template, day and person.
     *
     * @return array{created: int, nobody: int}  nobody = templates that found no one on the published rota
     */
    public function generate(string $date, ?int $siteId = null): array
    {
        $created = 0;
        $nobody = 0;
        $dow = (int) Carbon::parse($date)->isoWeekday();
        $q = TaskTemplate::where('is_active', true)->when($siteId, fn ($x) => $x->where('site_id', $siteId));
        foreach ($q->get() as $tpl) {
            if (! in_array($dow, $tpl->dayList(), true)) {
                continue;
            }
            $site = Site::find($tpl->site_id);
            if (! $site || ! $site->is_active) {
                continue;
            }
            $people = $this->rostered($site->id, $date, $tpl->job_title_id);
            if ($people->isEmpty()) {
                $nobody++;

                continue;
            }
            $base = ['site_id' => $site->id, 'template_id' => $tpl->id, 'title' => $tpl->title, 'kind' => $tpl->kind, 'instructions' => $tpl->instructions, 'priority' => $tpl->priority,
                'estimated_minutes' => $tpl->estimated_minutes, 'work_date' => $date, 'due_at' => $this->dueAt($site, $date, $tpl->due_time), 'steps' => $this->stepRows($tpl->steps), 'job_title_id' => $tpl->job_title_id, 'require_photo' => (bool) $tpl->require_photo, 'inspection_template_id' => $tpl->inspection_template_id];
            if ($tpl->assign_mode === 'pool') {
                if (! Task::where('template_id', $tpl->id)->where('work_date', $date)->exists()) {
                    Task::create($base + ['employee_id' => null]);
                    $created++;
                }

                continue;
            }
            foreach ($people as $e) {
                $row = Task::firstOrCreate(['template_id' => $tpl->id, 'work_date' => $date, 'employee_id' => $e->id], $base);
                $row->wasRecentlyCreated && $created++;
            }
        }

        return ['created' => $created, 'nobody' => $nobody];
    }

    /** Active employees on a published shift at the site that day, in the role (the shift's role, else the employee's own), and not on leave. */
    public function rostered(int $siteId, string $date, ?int $jobTitleId)
    {
        $shifts = RotaShift::where('status', 'published')->where('site_id', $siteId)->where('work_date', $date)->whereNotNull('employee_id')->get()->groupBy('employee_id');
        $emps = Employee::whereIn('id', $shifts->keys())->where('status', 'active')->get();
        $leave = app(LeaveService::class);

        return $emps->filter(function (Employee $e) use ($shifts, $jobTitleId, $leave, $date) {
            if ($leave->onLeave($e->id, $date)) {
                return false;
            }
            if (! $jobTitleId) {
                return true;
            }

            return $shifts[$e->id]->contains(fn ($s) => ($s->job_title_id ?? $e->job_title_id) === $jobTitleId);
        })->values();
    }

    /** @param array<string, mixed> $in */
    public function createOneOff(User $by, array $in): Task
    {
        $site = Site::find((int) ($in['site_id'] ?? 0)) ?? $this->fail('site_id', 'Choose a site.');
        $this->need($by, $site->id);
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 120) {
            $this->fail('title', 'Give it a name (up to 120 characters).');
        }
        $date = (string) ($in['work_date'] ?? '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            $this->fail('work_date', 'Enter the date like 2027-01-31.');
        }
        $eid = ($in['employee_id'] ?? '') === '' ? null : (int) $in['employee_id'];
        $jt = ($in['job_title_id'] ?? '') === '' ? null : (int) $in['job_title_id'];
        if (! $eid && ! $jt) {
            $this->fail('employee_id', 'Choose a person, or a job title so anyone in that role on shift can take it.');
        }
        if ($eid && ! Employee::where('id', $eid)->where('status', 'active')->exists()) {
            $this->fail('employee_id', 'Choose an active employee.');
        }
        $steps = $this->steps($in['steps'] ?? '');
        $t = Task::create(['site_id' => $site->id, 'title' => $title, 'kind' => $steps ? 'checklist' : 'task', 'instructions' => ($in['instructions'] ?? '') === '' ? null : mb_substr(trim((string) $in['instructions']), 0, 2000),
            'priority' => (int) ($in['priority'] ?? 1) === 2 ? 2 : 1, 'work_date' => $date, 'due_at' => $this->dueAt($site, $date, $this->time($in['due_time'] ?? '', 'due_time')),
            'employee_id' => $eid, 'job_title_id' => $eid ? null : $jt, 'steps' => $this->stepRows($steps), 'created_by' => $by->id, 'require_photo' => ! empty($in['require_photo'])]);
        Audit::record('task.create', 'task', $t->id, null, ['title' => $title, 'employee_id' => $eid, 'job_title_id' => $jt, 'work_date' => $date], null, $site->id);
        if ($eid && ($uid = Employee::where('id', $eid)->value('user_id'))) {
            Notifier::toUser((int) $uid, 'task', 'New task: '.$title, 'Due '.$t->due_at->copy()->setTimezone($site->timezone ?: 'UTC')->format('D H:i'), ['task_id' => $t->id]);
        }

        return $t;
    }

    public function cancel(User $by, Task $t): void
    {
        $this->need($by, $t->site_id);
        if (in_array($t->status, ['verified', 'cancelled'], true)) {
            throw new ApiError('That task is already closed.', 'BAD_STATE', 409);
        }
        $t->update(['status' => 'cancelled']);
        Audit::record('task.cancel', 'task', $t->id, null, null, null, $t->site_id);
    }

    // ------------------------------------------------------------ checking

    public function verify(User $by, Task $t, bool $approve, ?string $note): Task
    {
        $this->need($by, $t->site_id);

        return DB::transaction(function () use ($by, $t, $approve, $note) {
            $t = Task::lockForUpdate()->findOrFail($t->id);
            if ($t->status !== 'submitted') {
                throw new ApiError('Only submitted work can be checked.', 'BAD_STATE', 409);
            }
            $owner = $t->employee_id ? Employee::find($t->employee_id) : null;
            if ($owner && $owner->user_id && (int) $owner->user_id === (int) $by->id) {
                throw new ApiError('You cannot check your own work.', 'SELF_APPROVAL', 403);
            }
            $note = $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 255);
            if (! $approve && $note === null) {
                $this->fail('note', 'Say what must be fixed.');
            }
            if ($approve && $t->inspect_required && ! $this->inspectedPass($t)) {
                throw new ApiError('This task was picked for a spot check. Record a passing inspection first.', 'INSPECTION_NEEDED', 422);
            }
            if ($approve) {
                $t->update(['status' => 'verified', 'verified_by' => $by->id, 'verified_at' => now(), 'verify_note' => $note]);
            } else {
                $t->update(['status' => 'in_progress', 'reject_reason' => $note, 'rework_count' => $t->rework_count + 1, 'submitted_at' => null, 'verified_by' => null, 'verified_at' => null, 'escalated_at' => null, 'inspect_required' => false]);
            }
            Audit::record($approve ? 'task.verify' : 'task.reject', 'task', $t->id, null, ['note' => $note], null, $t->site_id);
            if ($owner?->user_id) {
                Notifier::toUser((int) $owner->user_id, 'task', ($approve ? 'Checked: ' : 'Sent back: ').$t->title, $note, ['task_id' => $t->id]);
            }

            return $t;
        });
    }

    /** Tell the managers of a site, once, about work that is past its time. Returns how many tasks were reported. */
    public function escalateOverdue(): int
    {
        $n = 0;
        $late = Task::whereIn('status', ['open', 'in_progress'])->whereNull('escalated_at')->where('due_at', '<', now()->subMinutes(15))->get();
        foreach ($late->groupBy('site_id') as $siteId => $rows) {
            $who = User::where('is_active', true)->get()->filter(fn (User $u) => $u->allows('tasks.manage') && $u->canSeeSite((int) $siteId));
            foreach ($rows as $t) {
                $name = $t->employee_id ? Employee::where('id', $t->employee_id)->value('display_name') : 'nobody yet';
                foreach ($who as $u) {
                    Notifier::toUser($u->id, 'task_overdue', 'Overdue: '.$t->title, 'Assigned to '.$name, ['task_id' => $t->id]);
                }
                $t->update(['escalated_at' => now()]);
                $n++;
            }
        }

        return $n;
    }

    // ------------------------------------------------------------ the worker

    private function mineQuery(Employee $e)
    {
        return Task::where('employee_id', $e->id);
    }

    private function own(Employee $e, int $id): Task
    {
        $t = Task::where('id', $id)->where('employee_id', $e->id)->first();
        if (! $t) {
            throw new ApiError('That task is not yours.', 'NOT_FOUND', 404);
        }

        return $t;
    }

    /**
     * What a person sees: their own tasks for the date, plus pool tasks they may take (rostered today at that site in the role).
     *
     * @return list<Task>
     */
    public function forEmployee(Employee $e, string $date): array
    {
        $mine = $this->mineQuery($e)->where('work_date', $date)->whereNotIn('status', ['cancelled'])->orderBy('due_at')->get();
        $pool = Task::whereNull('employee_id')->where('work_date', $date)->where('status', 'open')->get()->filter(function (Task $t) use ($e, $date) {
            return $this->rostered($t->site_id, $date, $t->job_title_id)->contains('id', $e->id);
        });

        return $mine->concat($pool)->sortBy(fn (Task $t) => [$t->status === 'verified' ? 1 : 0, $t->due_at->timestamp])->values()->all();
    }

    public function claim(Employee $e, int $id): Task
    {
        return DB::transaction(function () use ($e, $id) {
            $t = Task::lockForUpdate()->findOrFail($id);
            if ($t->employee_id || $t->status !== 'open') {
                throw new ApiError('Someone has already taken that task.', 'TAKEN', 409);
            }
            if (! $this->rostered($t->site_id, $t->work_date->format('Y-m-d'), $t->job_title_id)->contains('id', $e->id)) {
                throw new ApiError('That task is not for you today.', 'FORBIDDEN', 403);
            }
            $t->update(['employee_id' => $e->id]);

            return $t;
        });
    }

    public function start(Employee $e, int $id): Task
    {
        $t = $this->own($e, $id);
        if ($t->status === 'open') {
            $t->update(['status' => 'in_progress', 'started_at' => $t->started_at ?? now()]);
        }

        return $t->fresh();
    }

    public function tick(Employee $e, int $id, int $index, bool $done): Task
    {
        return DB::transaction(function () use ($e, $id, $index, $done) {
            $t = Task::lockForUpdate()->findOrFail($id);
            if ((int) $t->employee_id !== $e->id) {
                throw new ApiError('That task is not yours.', 'NOT_FOUND', 404);
            }
            if (! in_array($t->status, ['open', 'in_progress'], true)) {
                throw new ApiError('That task is no longer being worked on.', 'BAD_STATE', 409);
            }
            $steps = $t->steps ?? [];
            if (! isset($steps[$index])) {
                throw new ApiError('No such step.', 'NOT_FOUND', 404);
            }
            $steps[$index]['done'] = $done;
            $steps[$index]['at'] = $done ? now()->toIso8601String() : null;
            $t->update(['steps' => $steps, 'status' => 'in_progress', 'started_at' => $t->started_at ?? now()]);

            return $t;
        });
    }

    public function submit(Employee $e, int $id, ?string $note): Task
    {
        return DB::transaction(function () use ($e, $id, $note) {
            $t = Task::lockForUpdate()->findOrFail($id);
            if ((int) $t->employee_id !== $e->id) {
                throw new ApiError('That task is not yours.', 'NOT_FOUND', 404);
            }
            if (! in_array($t->status, ['open', 'in_progress'], true)) {
                throw new ApiError('That task is already handed in.', 'BAD_STATE', 409);
            }
            $left = collect($t->steps ?? [])->where('done', false)->count();
            if ($left > 0) {
                throw new ApiError("Tick every step first ($left left).", 'STEPS_LEFT', 422);
            }
            if ($t->require_photo && ! TaskPhoto::where('task_id', $t->id)->exists()) {
                throw new ApiError('Take a photo first. This task needs one as proof.', 'PHOTO_NEEDED', 422);
            }
            $pct = $t->template_id ? (int) TaskTemplate::where('id', $t->template_id)->value('inspect_pct') : 0;
            $pick = $t->inspection_template_id && $pct > 0 && random_int(1, 100) <= $pct;      // picked at random for a spot check
            $t->update(['inspect_required' => $pick, 'status' => 'submitted', 'submitted_at' => now(), 'note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 500), 'reject_reason' => null]);

            return $t;
        });
    }

    /**
     * Reliability for a person over dates: tasks given, handed in, handed in on time, and sent back. Tasks still open but already late count against on-time.
     *
     * @return array{assigned: int, done: int, on_time: int, rework: int, on_time_pct: ?int}
     */
    public function stats(int $employeeId, string $from, string $to): array
    {
        $rows = Task::where('employee_id', $employeeId)->where('status', '!=', 'cancelled')->whereBetween('work_date', [$from, $to])->get();
        $done = $rows->whereIn('status', ['submitted', 'verified']);
        $onTime = $done->filter(fn (Task $t) => $t->submitted_at && $t->submitted_at->lte($t->due_at))->count();
        $judged = $done->count() + $rows->filter(fn (Task $t) => $t->isOverdue())->count();

        return ['assigned' => $rows->count(), 'done' => $done->count(), 'on_time' => $onTime, 'rework' => (int) $rows->sum('rework_count'), 'on_time_pct' => $judged > 0 ? (int) round($onTime / $judged * 100) : null];
    }

    // ------------------------------------------------------------ photos and spot checks

    public const MAX_PHOTOS = 6;

    private const MAX_PHOTO_BYTES = 6 * 1024 * 1024;

    /** Has a passing inspection been recorded for this task since it was handed in? */
    public function inspectedPass(Task $t): bool
    {
        $q = Inspection::where('task_id', $t->id)->where('passed', true);
        $t->submitted_at && $q->where('inspected_at', '>=', $t->submitted_at);

        return $q->exists();
    }

    /** A worker adds a photo to their own task while it is being worked on. */
    public function addPhoto(Employee $e, int $taskId, \Illuminate\Http\UploadedFile $file): TaskPhoto
    {
        $t = $this->own($e, $taskId);
        if (! in_array($t->status, ['open', 'in_progress'], true)) {
            throw new ApiError('That task is already handed in.', 'BAD_STATE', 409);
        }
        if (! $file->isValid() || $file->getSize() > self::MAX_PHOTO_BYTES) {
            throw new ApiError('The photo is too big (6 MB at most).', 'PHOTO_INVALID', 422);
        }
        $info = @getimagesize($file->getRealPath());
        $ext = match ($info[2] ?? 0) {
            IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', default => null,
        };
        if (! $ext) {
            throw new ApiError('That file is not a photo (JPEG, PNG or WebP).', 'PHOTO_INVALID', 422);
        }
        if (TaskPhoto::where('task_id', $t->id)->count() >= self::MAX_PHOTOS) {
            throw new ApiError('At most '.self::MAX_PHOTOS.' photos per task.', 'PHOTO_LIMIT', 422);
        }
        $path = $file->storeAs("task-photos/{$t->id}", bin2hex(random_bytes(10)).'.'.$ext, 'local');
        $t->status === 'open' && $t->update(['status' => 'in_progress', 'started_at' => $t->started_at ?? now()]);

        return TaskPhoto::create(['task_id' => $t->id, 'employee_id' => $e->id, 'path' => $path, 'bytes' => (int) $file->getSize()]);
    }

    public function removePhoto(Employee $e, int $taskId, int $photoId): void
    {
        $t = $this->own($e, $taskId);
        if (! in_array($t->status, ['open', 'in_progress'], true)) {
            throw new ApiError('That task is already handed in.', 'BAD_STATE', 409);
        }
        $p = TaskPhoto::where('id', $photoId)->where('task_id', $t->id)->first() ?? throw new ApiError('No such photo.', 'NOT_FOUND', 404);
        \Illuminate\Support\Facades\Storage::disk('local')->delete($p->path);
        $p->delete();
    }

    /** Full path of a photo for the person it belongs to. */
    public function photoPathForEmployee(Employee $e, int $taskId, int $photoId): string
    {
        $t = $this->own($e, $taskId);

        return $this->photoFile(TaskPhoto::where('id', $photoId)->where('task_id', $t->id)->first());
    }

    /** Full path of a photo for a manager who may see the task's site. */
    public function photoPathForManager(User $by, int $photoId): string
    {
        $p = TaskPhoto::find($photoId);
        $t = $p ? Task::find($p->task_id) : null;
        if (! $t) {
            throw new ApiError('No such photo.', 'NOT_FOUND', 404);
        }
        $this->need($by, $t->site_id);

        return $this->photoFile($p);
    }

    private function photoFile(?TaskPhoto $p): string
    {
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        if (! $p || ! $disk->exists($p->path)) {
            throw new ApiError('No such photo.', 'NOT_FOUND', 404);
        }

        return $disk->path($p->path);
    }

    /** @return array<string, mixed> one task as the phone app and the board show it */
    public function present(Task $t, ?string $tz = null): array
    {
        $steps = $t->steps ?? [];

        return ['id' => $t->id, 'title' => $t->title, 'kind' => $t->kind, 'instructions' => $t->instructions, 'priority' => (int) $t->priority, 'status' => $t->status, 'label' => $t->label(), 'overdue' => $t->isOverdue(),
            'due' => $t->due_at->toIso8601String(), 'due_local' => $t->due_at->copy()->setTimezone($tz ?: 'UTC')->format('H:i'), 'minutes' => $t->estimated_minutes, 'pool' => $t->employee_id === null,
            'steps' => array_values(array_map(fn ($s) => ['text' => $s['text'], 'done' => (bool) $s['done']], $steps)), 'steps_done' => collect($steps)->where('done', true)->count(),
            'photo_required' => (bool) $t->require_photo, 'photos' => TaskPhoto::where('task_id', $t->id)->orderBy('id')->pluck('id')->all(), 'rework' => (int) $t->rework_count, 'reject_reason' => $t->reject_reason, 'note' => $t->note, 'verify_note' => $t->verify_note];
    }
}
