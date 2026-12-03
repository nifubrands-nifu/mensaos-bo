<?php

namespace App\Services;

use App\Mail\StaffNoticeMail;
use App\Models\ComplianceKind;
use App\Models\ComplianceNotice;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\User;
use App\Services\Push\Notifier;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Staff health certificates and tests, from the date of issue to the date of expiry.
 *
 * A "kind" says what is tracked (health certificate, food handler certificate, medical test), how long it normally stays valid and whether every
 * employee must hold a current one. A person's current record for a kind is the newest one not removed, so adding a renewal retires the old
 * one's warnings. States: valid, expiring (inside the warning window), expired, failed (a test result of fail), pending, missing (required, none
 * held) and none (optional, none held). The daily run warns 30, 14 and 7 days ahead and once when expired: in the app to the people who manage
 * documents, and by email to the employee. Each notice goes out once per document, threshold, channel and recipient.
 */
class ComplianceService
{
    public const THRESHOLDS = [30, 14, 7];

    /** worst first: this is the order a person's overall state is picked in */
    public const RANK = ['expired' => 0, 'failed' => 1, 'missing' => 2, 'expiring' => 3, 'pending' => 4, 'valid' => 5, 'none' => 6];

    public function __construct(private readonly HrService $hr) {}

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    // ------------------------------------------------------------ what is tracked

    /** @return Collection<int, ComplianceKind> */
    public function kinds(bool $activeOnly = true): Collection
    {
        return ComplianceKind::when($activeOnly, fn ($q) => $q->where('is_active', true))->orderBy('name')->get();
    }

    public function saveKind(User $by, ?ComplianceKind $k, array $in): ComplianceKind
    {
        $this->need($by, 'hr.approve');
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $this->fail('name', 'Enter a name.');
        }
        $code = strtolower(trim((string) ($in['code'] ?? '')));
        if (! $k && ! preg_match('/^[a-z0-9_]{2,30}$/', $code)) {
            $this->fail('code', 'The code is 2 to 30 letters, digits or underscores.');
        }
        if (! $k && ComplianceKind::where('code', $code)->exists()) {
            $this->fail('code', 'That code is already used.');
        }
        $type = (string) ($in['doc_type'] ?? 'health_cert');
        if (! isset(HrService::DOC_TYPES[$type])) {
            $this->fail('doc_type', 'Choose a type.');
        }
        $num = function (string $f, int $max) use ($in) {
            $v = trim((string) ($in[$f] ?? ''));
            if ($v === '') {
                return null;
            }
            if (! ctype_digit($v) || (int) $v < 1 || (int) $v > $max) {
                $this->fail($f, "Enter a whole number from 1 to $max, or leave it empty.");
            }

            return (int) $v;
        };
        $data = ['name' => $name, 'doc_type' => $type, 'validity_days' => $num('validity_days', 3650), 'warn_days' => $num('warn_days', 365),
            'is_required' => ! empty($in['is_required']), 'is_active' => ! array_key_exists('is_active', $in) || ! empty($in['is_active'])];

        return $k ? tap($k)->update($data) : ComplianceKind::create($data + ['code' => $code]);
    }

    public function warnDays(ComplianceKind $k): int
    {
        return (int) ($k->warn_days ?: config('backoffice.hr.doc_warn_days', 30));
    }

    // ------------------------------------------------------------ states

    /**
     * The newest record not removed, for each employee and kind.
     *
     * @param  iterable<int>  $employeeIds
     * @return array<int, array<int, EmployeeDocument>> employee id => kind id => document
     */
    public function current(iterable $employeeIds): array
    {
        $out = [];
        EmployeeDocument::whereNull('removed_at')->whereNotNull('kind_id')->whereIn('employee_id', collect($employeeIds)->all())
            ->orderBy('issued_on')->orderBy('id')->get()->each(function (EmployeeDocument $d) use (&$out) {
                $out[$d->employee_id][$d->kind_id] = $d;       // later rows replace earlier ones, so the newest is kept
            });

        return $out;
    }

    /** @return array{state: string, days: ?int} */
    public function stateOf(?EmployeeDocument $d, ComplianceKind $k, ?Carbon $today = null): array
    {
        $today ??= now()->startOfDay();
        if (! $d) {
            return ['state' => $k->is_required ? 'missing' : 'none', 'days' => null];
        }
        $days = $d->expires_on ? (int) $today->diffInDays($d->expires_on->copy()->startOfDay(), false) : null;
        $state = match (true) {
            $d->result === 'fail' => 'failed',
            $days !== null && $days < 0 => 'expired',
            $d->result === 'pending' => 'pending',
            $days !== null && $days <= $this->warnDays($k) => 'expiring',
            default => 'valid',
        };

        return ['state' => $state, 'days' => $days];
    }

    /**
     * A row per employee the user can see (not left), with a cell per kind and the worst state overall.
     *
     * @param  array<string, mixed>  $f  q, site, state
     * @return array{kinds: Collection, rows: list<array<string, mixed>>, counts: array<string, int>}
     */
    public function matrix(User $u, array $f = []): array
    {
        $this->need($u, 'hr.documents');
        $kinds = $this->kinds();
        $q = $this->hr->scope($u)->where('status', '!=', 'left')->orderBy('display_name');
        if (! empty($f['q'])) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $f['q']).'%';
            $q->where(fn ($w) => $w->where('display_name', 'like', $like)->orWhere('number', 'like', $like));
        }
        if (! empty($f['site'])) {
            $q->whereIn('employees.id', \App\Models\EmployeeAssignment::where('site_id', (int) $f['site'])->select('employee_id'));
        }
        $people = $q->limit(600)->get();
        $cur = $this->current($people->pluck('id'));
        $today = now()->startOfDay();
        $rows = [];
        $counts = array_fill_keys(array_keys(self::RANK), 0);
        foreach ($people as $e) {
            $cells = [];
            $worst = 'none';
            foreach ($kinds as $k) {
                $c = $this->stateOf($cur[$e->id][$k->id] ?? null, $k, $today) + ['doc' => $cur[$e->id][$k->id] ?? null];
                $cells[$k->id] = $c;
                if (self::RANK[$c['state']] < self::RANK[$worst]) {
                    $worst = $c['state'];
                }
            }
            $counts[$worst]++;
            if (! empty($f['state']) && ($f['state'] === 'attention' ? self::RANK[$worst] > self::RANK['expiring'] : $worst !== $f['state'])) {
                continue;
            }
            $rows[] = ['employee' => $e, 'cells' => $cells, 'state' => $worst];
        }

        return ['kinds' => $kinds, 'rows' => $rows, 'counts' => $counts];
    }

    /** @return list<array{kind: ComplianceKind, state: string, days: ?int, doc: ?EmployeeDocument}> one person's current state for every tracked kind */
    public function cells(Employee $e): array
    {
        $cur = $this->current([$e->id]);
        $today = now()->startOfDay();

        return $this->kinds()->map(fn (ComplianceKind $k) => ['kind' => $k, 'doc' => $cur[$e->id][$k->id] ?? null] + $this->stateOf($cur[$e->id][$k->id] ?? null, $k, $today))->all();
    }

    /**
     * The worst state for each of the given employees, for the staff cards.
     *
     * @param  iterable<int>  $employeeIds
     * @return array<int, string>
     */
    public function overall(iterable $employeeIds): array
    {
        $ids = collect($employeeIds)->all();
        $kinds = $this->kinds();
        $cur = $this->current($ids);
        $today = now()->startOfDay();
        $out = [];
        foreach ($ids as $id) {
            $worst = 'none';
            foreach ($kinds as $k) {
                $s = $this->stateOf($cur[$id][$k->id] ?? null, $k, $today)['state'];
                if (self::RANK[$s] < self::RANK[$worst]) {
                    $worst = $s;
                }
            }
            $out[$id] = $worst;
        }

        return $out;
    }

    // ------------------------------------------------------------ the rota

    /** Set whether a lapsed certificate blocks the rota, the grace period, and which job titles must hold it. @param array<string, mixed> $in */
    public function saveRotaRule(User $by, ComplianceKind $k, array $in): ComplianceKind
    {
        $this->need($by, 'hr.approve');
        $grace = trim((string) ($in['grace_days'] ?? '0'));
        if ($grace === '') {
            $grace = '0';
        }
        if (! ctype_digit($grace) || (int) $grace > 365) {
            $this->fail('grace_days', 'The grace period is whole days, from 0 to 365.');
        }
        $titles = collect((array) ($in['job_title_ids'] ?? []))->map(fn ($v) => (int) $v)->filter()->unique()->values();
        if ($titles->isNotEmpty() && \App\Models\JobTitle::whereIn('id', $titles)->count() !== $titles->count()) {
            $this->fail('job_title_ids', 'Choose job titles from the list.');
        }
        $blocks = ! empty($in['blocks_rota']);
        DB::transaction(function () use ($by, $k, $grace, $titles, $blocks) {
            $before = ['blocks_rota' => $k->blocks_rota, 'grace_days' => $k->grace_days, 'job_titles' => $k->jobTitleIds()];
            $k->update(['blocks_rota' => $blocks, 'grace_days' => (int) $grace]);
            DB::table('compliance_kind_job_titles')->where('kind_id', $k->id)->delete();
            DB::table('compliance_kind_job_titles')->insert($titles->map(fn ($t) => ['kind_id' => $k->id, 'job_title_id' => $t])->all());
            Audit::record('compliance.rota_rule', 'compliance_kind', $k->id, $before, ['blocks_rota' => $blocks, 'grace_days' => (int) $grace, 'job_titles' => $titles->all()]);
        });

        return $k->fresh();
    }

    /**
     * What a person's certificates mean for being put on the rota on a date. Only certificate types that block the rota count, and only those the person's
     * role needs (required for everyone, or linked to the role of the shift). A lapsed or missing one blocks; inside its grace period it only warns;
     * a failed test blocks; a result still pending warns. The date is the day worked, so a certificate that ends on the 5th blocks shifts from the 6th
     * (or after its grace period).
     *
     * @return list<array{level: string, message: string}> level is block or warn
     */
    public function rotaIssues(Employee $e, ?int $jobTitleId, string $date): array
    {
        $role = $jobTitleId ?? $e->job_title_id;
        $links = DB::table('compliance_kind_job_titles')->select('kind_id', 'job_title_id')->get()->groupBy('kind_id');
        $kinds = $this->kinds()->filter(fn (ComplianceKind $k) => $k->blocks_rota && ($k->is_required || ($role && ($links[$k->id] ?? collect())->contains('job_title_id', $role))));
        if ($kinds->isEmpty()) {
            return [];
        }
        $cur = $this->current([$e->id])[$e->id] ?? [];
        $day = Carbon::parse($date)->startOfDay();
        $out = [];
        foreach ($kinds as $k) {
            $d = $cur[$k->id] ?? null;
            $who = $e->display_name;
            if (! $d) {
                $out[] = ['level' => 'block', 'message' => "$who has no {$k->name} on record, which this role needs."];

                continue;
            }
            if ($d->result === 'fail') {
                $out[] = ['level' => 'block', 'message' => "$who failed the {$k->name}."];

                continue;
            }
            if ($d->expires_on && $d->expires_on->copy()->startOfDay()->lt($day)) {
                $end = $d->expires_on->copy()->startOfDay();
                $graceEnd = $end->copy()->addDays((int) $k->grace_days);
                if ($k->grace_days > 0 && $graceEnd->gte($day)) {
                    $out[] = ['level' => 'warn', 'message' => "$who's {$k->name} ended on ".$end->format('j M Y').'; the grace period runs to '.$graceEnd->format('j M Y').'. Renew it before then.'];
                } else {
                    $out[] = ['level' => 'block', 'message' => "$who's {$k->name} ended on ".$end->format('j M Y').($k->grace_days > 0 ? " (grace period to {$graceEnd->format('j M Y')} also over)" : '').'.'];
                }

                continue;
            }
            if ($d->result === 'pending') {
                $out[] = ['level' => 'warn', 'message' => "$who's {$k->name} result is still pending."];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------ notices

    /** Send the notices that are due today. Returns how many were sent. */
    public function run(?Carbon $today = null): int
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $sent = 0;
        $kinds = $this->kinds();
        $people = Employee::where('status', '!=', 'left')->get();
        $cur = $this->current($people->pluck('id'));
        $users = User::where('is_active', true)->get()->filter(fn (User $u) => $u->allows('hr.documents'));

        foreach ($people as $e) {
            foreach ($kinds as $k) {
                $d = $cur[$e->id][$k->id] ?? null;
                if (! $d || ! $d->expires_on || $d->result === 'fail') {
                    continue;
                }
                $days = (int) $today->diffInDays($d->expires_on->copy()->startOfDay(), false);
                $thresholds = collect(self::THRESHOLDS)->push($this->warnDays($k))->unique()->filter(fn ($t) => $t <= max($this->warnDays($k), 7))->sort()->values();
                $label = $days < 0 ? 'expired' : ($thresholds->first(fn ($t) => $days <= $t) !== null ? 'd'.$thresholds->first(fn ($t) => $days <= $t) : null);
                if ($label === null) {
                    continue;
                }
                $when = $days < 0 ? 'expired on '.$d->expires_on->format('j M Y') : ($days === 0 ? 'expires today' : "expires on {$d->expires_on->format('j M Y')} ($days day(s) left)");
                $title = "{$k->name}: {$e->display_name}";
                $line = "{$e->display_name}'s {$k->name} $when.";

                foreach ($users as $u) {
                    if ($this->hr->canSee($u, $e)) {
                        $sent += $this->once($d, $e, $label, 'app', 'user:'.$u->id, function () use ($u, $title, $line, $e, $d) {
                            Notifier::toUser($u->id, 'compliance', mb_substr($title, 0, 80), $line, ['type' => 'employee', 'id' => $e->id, 'document' => $d->id]);
                        });
                    }
                }
                // A lapsed certificate that blocks the rota while the person still has published shifts ahead: tell the managers, once per record.
                if ($k->blocks_rota && $days < 0 && $d->expires_on->copy()->startOfDay()->addDays((int) $k->grace_days)->lt($today)) {
                    $ahead = \App\Models\RotaShift::where('employee_id', $e->id)->where('status', 'published')->where('work_date', '>=', $today->toDateString())->count();
                    if ($ahead > 0) {
                        foreach ($users as $u) {
                            if ($this->hr->canSee($u, $e)) {
                                $sent += $this->once($d, $e, 'rota-block', 'app', 'user:'.$u->id, fn () => Notifier::toUser($u->id, 'compliance', mb_substr("Rota at risk: {$e->display_name}", 0, 80), "{$e->display_name}'s {$k->name} has lapsed but they have $ahead published shift(s) ahead. Renew it or change the rota.", ['type' => 'employee', 'id' => $e->id, 'document' => $d->id]));
                            }
                        }
                    }
                }
                if ($e->user_id && ! $users->contains('id', $e->user_id)) {
                    $sent += $this->once($d, $e, $label, 'app', 'user:'.$e->user_id, fn () => Notifier::toUser($e->user_id, 'compliance', mb_substr("Your {$k->name}", 0, 80), "Your {$k->name} $when.", ['type' => 'employee', 'id' => $e->id]));
                }
                if ($e->email && config('backoffice.hr.compliance_email_employee', true)) {
                    $subject = $days < 0 ? "Your {$k->name} has expired" : "Your {$k->name} is due for renewal";
                    $sent += $this->once($d, $e, $label, 'email', strtolower($e->email), fn () => Mail::to($e->email)->send(new StaffNoticeMail($subject,
                        "Hello {$e->first_name},\n\nYour {$k->name} $when. Please arrange a renewal and give the new certificate to your manager.")));
                }
            }
        }

        return $sent;
    }

    private function once(EmployeeDocument $d, Employee $e, string $kind, string $channel, string $recipient, callable $send): int
    {
        if (ComplianceNotice::where(['document_id' => $d->id, 'kind' => $kind, 'channel' => $channel, 'recipient' => $recipient])->exists()) {
            return 0;
        }
        try {
            $send();
        } catch (Throwable $ex) {
            report($ex);

            return 0;                                      // nothing is recorded, so tomorrow's run tries again
        }
        ComplianceNotice::create(['document_id' => $d->id, 'employee_id' => $e->id, 'kind' => $kind, 'channel' => $channel, 'recipient' => $recipient, 'status' => 'sent', 'sent_at' => now()]);

        return 1;
    }
}
