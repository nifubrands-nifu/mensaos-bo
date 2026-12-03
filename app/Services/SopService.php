<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Sop;
use App\Models\SopVersion;
use App\Models\User;
use App\Services\Push\Notifier;
use App\Support\ApiError;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Standard operating procedures. Each edit is a new version; publishing replaces the one staff read and archives the old one. Staff who must read it
 * (by job title and site) acknowledge a version once, and a new published version means they must read and acknowledge again.
 */
class SopService
{
    public function __construct(private readonly HrService $hr) {}

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u): void
    {
        if (! $u->allows('hr.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    /** @param array<string, mixed> $in title, department_id, review_months, job_title_ids, site_ids */
    public function save(User $by, ?Sop $sop, array $in): Sop
    {
        $this->need($by);
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 120) {
            $this->fail('title', 'Give the procedure a name (up to 120 characters).');
        }
        $dept = ($in['department_id'] ?? '') === '' ? null : (int) $in['department_id'];
        if ($dept && ! DB::table('departments')->where('id', $dept)->exists()) {
            $this->fail('department_id', 'Choose a department from the list.');
        }
        $rev = ($in['review_months'] ?? '') === '' ? null : (int) $in['review_months'];
        if ($rev !== null && ($rev < 1 || $rev > 60)) {
            $this->fail('review_months', 'Review every 1 to 60 months, or leave it blank.');
        }
        $jt = collect((array) ($in['job_title_ids'] ?? []))->map(fn ($v) => (int) $v)->filter()->unique()->values();
        $sites = collect((array) ($in['site_ids'] ?? []))->map(fn ($v) => (int) $v)->filter()->unique()->values();
        if ($jt->isNotEmpty() && DB::table('job_titles')->whereIn('id', $jt)->count() !== $jt->count()) {
            $this->fail('job_title_ids', 'Choose job titles from the list.');
        }
        if ($sites->isNotEmpty() && DB::table('sites')->whereIn('id', $sites)->count() !== $sites->count()) {
            $this->fail('site_ids', 'Choose sites from the list.');
        }
        $must = ! empty($in['must_read']);

        return DB::transaction(function () use ($by, $sop, $title, $dept, $rev, $jt, $sites, $must) {
            $data = ['title' => $title, 'department_id' => $dept, 'review_months' => $rev];
            $sop = $sop ? tap($sop)->update($data) : Sop::create($data + ['owner_id' => $by->id, 'is_active' => true]);
            DB::table('sop_assignments')->where('sop_id', $sop->id)->delete();
            if ($must) {                                           // staff must read it; without this it is an open library entry
                $rows = [];
                foreach ($jt->isEmpty() ? [null] : $jt as $j) {
                    foreach ($sites->isEmpty() ? [null] : $sites as $s) {
                        $rows[] = ['sop_id' => $sop->id, 'job_title_id' => $j, 'site_id' => $s];
                    }
                }
                DB::table('sop_assignments')->insert($rows);
            }
            Audit::record('sop.save', 'sop', $sop->id, null, $data + ['must_read' => $must, 'job_titles' => $jt->all(), 'sites' => $sites->all()]);

            return $sop;
        });
    }

    public function setActive(User $by, Sop $sop, bool $on): void
    {
        $this->need($by);
        $sop->update(['is_active' => $on]);
        Audit::record($on ? 'sop.on' : 'sop.off', 'sop', $sop->id, null, null);
    }

    /** Write the next version as a draft (or change the draft that is already open). Staff keep reading the published one until this is published. */
    public function saveDraft(User $by, Sop $sop, string $body, ?string $note): SopVersion
    {
        $this->need($by);
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 60000) {
            $this->fail('body', 'Write the procedure (up to 60,000 characters).');
        }
        $note = $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 255);

        return DB::transaction(function () use ($by, $sop, $body, $note) {
            Sop::lockForUpdate()->findOrFail($sop->id);
            $draft = SopVersion::where('sop_id', $sop->id)->where('status', 'draft')->first();
            if ($draft) {
                $draft->update(['body' => $body, 'change_note' => $note]);

                return $draft;
            }
            $n = (int) SopVersion::where('sop_id', $sop->id)->max('number') + 1;

            return SopVersion::create(['sop_id' => $sop->id, 'number' => $n, 'body' => $body, 'change_note' => $note, 'status' => 'draft', 'created_by' => $by->id]);
        });
    }

    /** Publish the open draft. Everyone who must read it has to acknowledge this version, and is told. */
    public function publish(User $by, Sop $sop): SopVersion
    {
        $this->need($by);
        $v = DB::transaction(function () use ($by, $sop) {
            Sop::lockForUpdate()->findOrFail($sop->id);
            $draft = SopVersion::where('sop_id', $sop->id)->where('status', 'draft')->first() ?? throw new ApiError('There is no draft to publish.', 'NO_DRAFT', 422);
            SopVersion::where('sop_id', $sop->id)->where('status', 'published')->update(['status' => 'archived']);
            $draft->update(['status' => 'published', 'published_at' => now(), 'published_by' => $by->id]);
            $sop->update(['current_version_id' => $draft->id, 'next_review_on' => $sop->review_months ? now()->addMonths($sop->review_months)->toDateString() : null]);
            Audit::record('sop.publish', 'sop', $sop->id, null, ['version' => $draft->number]);

            return $draft;
        });
        foreach ($this->requiredEmployees($sop) as $e) {
            if ($e->user_id) {
                Notifier::toUser((int) $e->user_id, 'sop', 'Read: '.$sop->title, $v->number > 1 ? 'A new version needs your acknowledgement.' : 'A new procedure needs your acknowledgement.', ['sop_id' => $sop->id]);
            }
        }

        return $v;
    }

    /** @return Collection<int, Employee> active employees who must acknowledge this procedure (none when it is an open library entry) */
    public function requiredEmployees(Sop $sop): Collection
    {
        $rules = DB::table('sop_assignments')->where('sop_id', $sop->id)->get();
        if ($rules->isEmpty()) {
            return collect();
        }
        $sitesOf = DB::table('employee_assignments')->where('starts_on', '<=', now()->toDateString())->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', now()->toDateString()))->get()->groupBy('employee_id');

        return Employee::where('status', 'active')->get()->filter(function (Employee $e) use ($rules, $sitesOf) {
            $mine = ($sitesOf[$e->id] ?? collect())->pluck('site_id');

            return $rules->contains(fn ($r) => (! $r->job_title_id || (int) $r->job_title_id === (int) $e->job_title_id) && (! $r->site_id || $mine->contains((int) $r->site_id)));
        })->values();
    }

    /** @return array{required: int, done: int, missing: Collection<int, Employee>} for the current published version, limited to people the user may see */
    public function progress(User $by, Sop $sop): array
    {
        $req = $this->requiredEmployees($sop)->filter(fn (Employee $e) => $this->hr->canSee($by, $e))->values();
        $done = $sop->current_version_id ? DB::table('sop_acknowledgements')->where('sop_version_id', $sop->current_version_id)->pluck('employee_id') : collect();

        return ['required' => $req->count(), 'done' => $req->whereIn('id', $done)->count(), 'missing' => $req->whereNotIn('id', $done)->values()];
    }

    // ------------------------------------------------------------ the reader

    /**
     * What a person sees: procedures they must read (with whether this version is acknowledged), then the open library.
     *
     * @return list<array{sop: Sop, version: SopVersion, required: bool, acknowledged: bool}>
     */
    public function forEmployee(Employee $e): array
    {
        $out = [];
        foreach (Sop::where('is_active', true)->whereNotNull('current_version_id')->orderBy('title')->get() as $sop) {
            $hasRules = DB::table('sop_assignments')->where('sop_id', $sop->id)->exists();
            $required = $hasRules && $this->requiredEmployees($sop)->contains('id', $e->id);
            if ($hasRules && ! $required) {
                continue;
            }
            $v = SopVersion::find($sop->current_version_id);
            $ack = DB::table('sop_acknowledgements')->where('sop_version_id', $v->id)->where('employee_id', $e->id)->exists();
            $out[] = ['sop' => $sop, 'version' => $v, 'required' => $required, 'acknowledged' => $ack];
        }
        usort($out, fn ($a, $b) => [$b['required'] && ! $b['acknowledged'], $a['sop']->title] <=> [$a['required'] && ! $a['acknowledged'], $b['sop']->title]);

        return $out;
    }

    /** @return array{sop: Sop, version: SopVersion, required: bool, acknowledged: bool} */
    public function read(Employee $e, int $sopId): array
    {
        foreach ($this->forEmployee($e) as $row) {
            if ($row['sop']->id === $sopId) {
                return $row;
            }
        }
        throw new ApiError('That procedure is not available to you.', 'NOT_FOUND', 404);
    }

    public function acknowledge(Employee $e, int $sopId): SopVersion
    {
        $row = $this->read($e, $sopId);
        DB::table('sop_acknowledgements')->insertOrIgnore(['sop_version_id' => $row['version']->id, 'employee_id' => $e->id, 'acknowledged_at' => now()]);

        return $row['version'];
    }
}
