<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Inspection;
use App\Models\InspectionTemplate;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spot-check inspections. An inspection form lists what an inspector looks at. Each point is pass, fail or not applicable; the score is passes out of
 * passes plus fails. An inspection can judge a person's handed-in task: a failed one sends the task back, a passing one lets it be closed.
 * A person's inspection average is only shown once there are enough inspections to be fair.
 */
class InspectionService
{
    /** Inspections needed before an average is shown or used. */
    public const MIN_FOR_SCORE = 3;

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

    /** @param array<string, mixed> $in */
    public function saveTemplate(User $by, ?InspectionTemplate $tpl, array $in): InspectionTemplate
    {
        $site = Site::find((int) ($in['site_id'] ?? 0)) ?? $this->fail('site_id', 'Choose a site.');
        $this->need($by, $site->id);
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            $this->fail('name', 'Name the form (up to 120 characters), for example Washroom inspection.');
        }
        $lines = is_array($in['items'] ?? null) ? $in['items'] : preg_split('/\R/', (string) ($in['items'] ?? ''));
        $items = collect($lines)->map(fn ($l) => mb_substr(trim((string) $l), 0, 160))->filter()->values();
        if ($items->isEmpty() || $items->count() > 40) {
            $this->fail('items', 'List between 1 and 40 things to check, one per line.');
        }
        $mark = (int) ($in['pass_mark'] ?? 80);
        if ($mark < 1 || $mark > 100) {
            $this->fail('pass_mark', 'The pass mark is a percent between 1 and 100.');
        }
        if ($tpl && $tpl->site_id !== $site->id) {
            $this->need($by, $tpl->site_id);
        }
        $data = ['site_id' => $site->id, 'name' => $name, 'items' => $items->all(), 'pass_mark' => $mark];

        return DB::transaction(function () use ($by, $tpl, $data, $site) {
            $before = $tpl?->toArray();
            $tpl = $tpl ? tap($tpl)->update($data) : InspectionTemplate::create($data + ['created_by' => $by->id, 'is_active' => true]);
            Audit::record($before ? 'inspection.template.update' : 'inspection.template.create', 'inspection_template', $tpl->id, $before, $data, null, $site->id);

            return $tpl;
        });
    }

    public function setActive(User $by, InspectionTemplate $tpl, bool $on): void
    {
        $this->need($by, $tpl->site_id);
        $tpl->update(['is_active' => $on]);
    }

    public function deleteTemplate(User $by, InspectionTemplate $tpl): void
    {
        $this->need($by, $tpl->site_id);
        Audit::record('inspection.template.delete', 'inspection_template', $tpl->id, $tpl->toArray(), null, null, $tpl->site_id);
        $tpl->delete();                          // recorded inspections keep their own copy of the name and results
    }

    /**
     * Record an inspection.
     *
     * @param  array<string, mixed>  $in  template_id, results (one of pass, fail, na per point, in order), employee_id (optional), task_id (optional), zone, notes
     */
    public function record(User $by, array $in): Inspection
    {
        $tpl = InspectionTemplate::find((int) ($in['template_id'] ?? 0)) ?? $this->fail('template_id', 'Choose an inspection form.');
        $this->need($by, $tpl->site_id);
        $task = ($in['task_id'] ?? '') === '' ? null : (Task::find((int) $in['task_id']) ?? $this->fail('task_id', 'No such task.'));
        if ($task && $task->site_id !== $tpl->site_id) {
            $this->fail('task_id', 'That task belongs to another site.');
        }
        $eid = $task?->employee_id ?? (($in['employee_id'] ?? '') === '' ? null : (int) $in['employee_id']);
        if ($eid && ! Employee::where('id', $eid)->exists()) {
            $this->fail('employee_id', 'No such employee.');
        }
        if ($eid && Employee::where('id', $eid)->where('user_id', $by->id)->exists()) {
            throw new ApiError('You cannot inspect your own work.', 'SELF_APPROVAL', 403);
        }
        $given = array_values((array) ($in['results'] ?? []));
        $rows = [];
        $pass = 0;
        $fails = 0;
        foreach ($tpl->items as $i => $text) {
            $r = $given[$i] ?? null;
            if (! in_array($r, ['pass', 'fail', 'na'], true)) {
                $this->fail('results', 'Mark every point as pass, fail or not applicable.');
            }
            $r === 'pass' && $pass++;
            $r === 'fail' && $fails++;
            $rows[] = ['text' => $text, 'result' => $r];
        }
        $score = $pass + $fails > 0 ? (int) round($pass / ($pass + $fails) * 100) : null;
        $passed = $score !== null && $score >= $tpl->pass_mark;
        $notes = ($in['notes'] ?? '') === '' ? null : mb_substr(trim((string) $in['notes']), 0, 500);

        return DB::transaction(function () use ($by, $tpl, $task, $eid, $rows, $score, $passed, $notes, $in) {
            $i = Inspection::create(['site_id' => $tpl->site_id, 'inspection_template_id' => $tpl->id, 'name' => $tpl->name, 'employee_id' => $eid, 'task_id' => $task?->id, 'inspector_id' => $by->id,
                'zone' => ($in['zone'] ?? '') === '' ? null : mb_substr(trim((string) $in['zone']), 0, 80), 'results' => $rows, 'score_pct' => $score, 'pass_mark' => $tpl->pass_mark, 'passed' => $passed, 'notes' => $notes, 'inspected_at' => now()]);
            Audit::record('inspection.record', 'inspection', $i->id, null, ['score' => $score, 'passed' => $passed, 'employee_id' => $eid, 'task_id' => $task?->id], null, $tpl->site_id);
            // A failed inspection of handed-in work sends it back with the score as the reason.
            if ($task && $task->status === 'submitted' && ! $passed) {
                app(TaskService::class)->verify($by, $task, false, mb_substr('Failed inspection ('.($score ?? 0).'%, pass mark '.$tpl->pass_mark.'%)'.($notes ? ': '.$notes : ''), 0, 255));
            }

            return $i;
        });
    }

    /**
     * @return array{count: int, avg_pct: ?int, enough: bool} the average is null until there are MIN_FOR_SCORE inspections with a score
     */
    public function stats(int $employeeId, string $from, string $to): array
    {
        $rows = Inspection::where('employee_id', $employeeId)->whereNotNull('score_pct')->whereBetween('inspected_at', [$from.' 00:00:00', $to.' 23:59:59'])->pluck('score_pct');
        $enough = $rows->count() >= self::MIN_FOR_SCORE;

        return ['count' => $rows->count(), 'avg_pct' => $enough ? (int) round($rows->avg()) : null, 'enough' => $enough];
    }
}
