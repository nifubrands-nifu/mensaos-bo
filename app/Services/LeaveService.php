<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveLedger;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Leave types, balances and requests.
 *
 * A balance is the sum of an append-only ledger (annual grants, hand adjustments, days taken, reversals), never a stored number. A request counts
 * working days only (rest days and listed holidays are left out). It goes requested, then approved or rejected; cancelling an approved request
 * returns its days through a reversal row. Approval posts the days taken and cannot take a balance below zero unless the type allows it. Nobody
 * decides on their own request, and requests cannot overlap.
 */
class LeaveService
{
    public const EVENTS = ['requested' => 'Requested', 'recommended' => 'Recommended', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'];

    public const MOVES = ['approve' => ['requested', 'approved'], 'reject' => ['requested', 'rejected'], 'cancel' => ['requested,approved', 'cancelled']];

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

    private function date(mixed $v, string $field): string
    {
        $v = trim((string) $v);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            $this->fail($field, 'Dates look like 2026-12-31.');
        }

        return $v;
    }

    private function emp(User $by, Employee|int $e): Employee
    {
        $e = $e instanceof Employee ? $e : Employee::findOrFail($e);
        if (! $this->hr->canSee($by, $e)) {
            throw new ApiError('That employee is not available to you.', 'FORBIDDEN', 403);
        }

        return $e;
    }

    private function notSelf(User $by, Employee $e): void
    {
        if ($e->user_id && $e->user_id === $by->id) {
            throw new ApiError('You cannot decide on your own leave.', 'SELF_APPROVAL', 403);
        }
    }

    // ------------------------------------------------------------ set-up

    public function saveType(User $by, ?LeaveType $t, array $in): LeaveType
    {
        $this->need($by, 'hr.approve');
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        if (! preg_match('/^[A-Z0-9_-]{2,20}$/', $code)) {
            $this->fail('code', 'The code is 2 to 20 letters, digits, dashes or underscores.');
        }
        if (LeaveType::where('code', $code)->when($t, fn ($q) => $q->where('id', '!=', $t->id))->exists()) {
            $this->fail('code', 'That code already exists.');
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $this->fail('name', 'Enter a name.');
        }
        $days = ($in['annual_days'] ?? '') === '' ? 0 : $in['annual_days'];
        if (! is_numeric($days) || (float) $days < 0 || (float) $days > 365 || fmod((float) $days * 2, 1) !== 0.0) {
            $this->fail('annual_days', 'Annual days is a number from 0 to 365 in steps of half a day.');
        }
        $bool = fn ($k, $d) => array_key_exists($k, $in) ? filter_var($in[$k], FILTER_VALIDATE_BOOLEAN) : $d;
        $data = ['code' => $code, 'name' => $name, 'is_paid' => $bool('is_paid', true), 'annual_days' => (float) $days, 'allow_negative' => $bool('allow_negative', false), 'is_active' => $bool('is_active', true)];
        $before = $t?->only(array_keys($data));
        $t = $t ? tap($t)->update($data) : LeaveType::create($data);
        Audit::record('leave_type.'.($before ? 'update' : 'create'), 'leave_type', $t->id, $before, $data);

        return $t;
    }

    public function addHoliday(User $by, mixed $date, string $name): Holiday
    {
        $this->need($by, 'hr.manage');
        $d = $this->date($date, 'on_date');
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            $this->fail('name', 'Enter the holiday name.');
        }
        if (Holiday::where('on_date', $d)->exists()) {
            $this->fail('on_date', 'That date is already a holiday.');
        }
        $h = Holiday::create(['on_date' => $d, 'name' => $name]);
        Audit::record('holiday.add', 'holiday', $h->id, null, ['on_date' => $d, 'name' => $name]);

        return $h;
    }

    public function removeHoliday(User $by, Holiday $h): void
    {
        $this->need($by, 'hr.manage');
        Audit::record('holiday.remove', 'holiday', $h->id, ['on_date' => $h->on_date->format('Y-m-d'), 'name' => $h->name]);
        $h->delete();
    }

    // ------------------------------------------------------------ balances

    /** Working days from $from to $to inclusive, without rest days and holidays. */
    public function workingDays(string $from, string $to): float
    {
        $rest = (array) config('backoffice.hr.rest_days', [6, 7]);
        $hol = Holiday::whereBetween('on_date', [$from, $to])->pluck('on_date')->map(fn ($d) => $d->format('Y-m-d'))->all();
        $n = 0;
        for ($d = Carbon::parse($from); $d->lte(Carbon::parse($to)); $d->addDay()) {
            if (! in_array($d->isoWeekday(), $rest, true) && ! in_array($d->toDateString(), $hol, true)) {
                $n++;
            }
        }

        return (float) $n;
    }

    public function balance(int $employeeId, int $typeId): float
    {
        return round((float) LeaveLedger::where('employee_id', $employeeId)->where('leave_type_id', $typeId)->sum('days'), 1);
    }

    public function pending(int $employeeId, int $typeId): float
    {
        return round((float) LeaveRequest::where('employee_id', $employeeId)->where('leave_type_id', $typeId)->where('status', 'requested')->sum('days'), 1);
    }

    /** One hand-posted adjustment (a correction or an extra grant), with a reason. */
    public function adjust(User $by, Employee $e, int $typeId, mixed $days, string $reason, mixed $on = null): LeaveLedger
    {
        $this->need($by, 'hr.manage');
        if (! is_numeric($days) || (float) $days === 0.0 || abs((float) $days) > 365 || fmod(abs((float) $days) * 2, 1) !== 0.0) {
            $this->fail('days', 'Enter days other than zero, in steps of half a day.');
        }
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }
        $date = $on ? $this->date($on, 'effective_on') : now()->toDateString();

        return DB::transaction(function () use ($by, $e, $typeId, $days, $reason, $date) {
            $e = $this->emp($by, Employee::lockForUpdate()->findOrFail($e->id));
            $this->notSelf($by, $e);
            $t = LeaveType::findOrFail($typeId);
            if ((float) $days < 0 && ! $t->allow_negative && $this->balance($e->id, $t->id) + (float) $days < 0) {
                throw new ApiError('That would take the balance below zero.', 'BELOW_ZERO', 422);
            }
            $row = LeaveLedger::create(['employee_id' => $e->id, 'leave_type_id' => $t->id, 'days' => (float) $days, 'kind' => 'adjustment', 'effective_on' => $date, 'reason' => mb_substr(trim($reason), 0, 255), 'user_id' => $by->id]);
            Audit::record('leave.adjust', 'employee', $e->id, null, ['type' => $t->code, 'days' => (float) $days], $reason);

            return $row;
        });
    }

    /** Grant each type's annual days to every active employee you can see, once per person, type and year. Returns grants made. */
    public function grantAnnual(User $by, int $year): int
    {
        $this->need($by, 'hr.approve');
        if ($year < 2000 || $year > 2100) {
            $this->fail('year', 'Enter a year.');
        }
        $types = LeaveType::where('is_active', true)->where('annual_days', '>', 0)->get();

        return DB::transaction(function () use ($by, $year, $types) {
            $n = 0;
            foreach ($this->hr->scope($by)->where('status', 'active')->get() as $e) {
                foreach ($types as $t) {
                    $key = "annual:$year";
                    if (LeaveLedger::where('employee_id', $e->id)->where('leave_type_id', $t->id)->where('period_key', $key)->exists()) {
                        continue;
                    }
                    LeaveLedger::create(['employee_id' => $e->id, 'leave_type_id' => $t->id, 'days' => $t->annual_days, 'kind' => 'annual', 'period_key' => $key, 'effective_on' => "$year-01-01", 'reason' => "Annual grant $year", 'user_id' => $by->id]);
                    $n++;
                }
            }
            Audit::record('leave.grant_annual', 'leave', $year, null, ['year' => $year, 'grants' => $n]);

            return $n;
        });
    }

    // ------------------------------------------------------------ requests

    public function request(User $by, Employee $e, int $typeId, mixed $from, mixed $to, bool $half, ?string $note, ?int $coverId = null, ?\Illuminate\Http\UploadedFile $file = null, bool $self = false): LeaveRequest
    {
        $self || $this->need($by, 'hr.manage');   // a person asking for their own leave (staff app) needs no HR permission
        $s = $this->date($from, 'starts_on');
        $en = $this->date($to ?: $from, 'ends_on');
        if ($en < $s) {
            $this->fail('ends_on', 'The last day cannot be before the first.');
        }
        if ($s > now()->addYears(2)->toDateString() || $s < now()->subDays(60)->toDateString()) {
            $this->fail('starts_on', 'Choose dates within the last 60 days and the next two years.');
        }
        if ($half && $s !== $en) {
            $this->fail('half_day', 'A half day is for a single date.');
        }
        $days = $half ? 0.5 : $this->workingDays($s, $en);
        if ($days <= 0) {
            $this->fail('starts_on', 'Those dates have no working days (rest days and holidays are not counted).');
        }

        $path = $name = null;
        if ($file) {
            if (! $file->isValid() || $file->getSize() > 5_000_000 || ! in_array(strtolower($file->getClientOriginalExtension()), ['pdf', 'jpg', 'jpeg', 'png'], true)) {
                $this->fail('file', 'Attach a PDF, JPG or PNG up to 5 MB.');
            }
            $name = mb_substr(preg_replace('/[^A-Za-z0-9._ -]/', '_', $file->getClientOriginalName()), 0, 190);
            $path = $file->storeAs("leave/{$e->id}", bin2hex(random_bytes(8)).'.'.strtolower($file->getClientOriginalExtension()), 'local');
        }
        if ($coverId) {
            $cover = Employee::find($coverId);
            if (! $cover || $cover->status !== 'active' || $cover->id === $e->id) {
                $this->fail('cover_employee_id', 'Choose another active employee to cover.');
            }
            if (LeaveRequest::where('employee_id', $cover->id)->where('status', 'approved')->where('starts_on', '<=', $en)->where('ends_on', '>=', $s)->exists()) {
                $this->fail('cover_employee_id', $cover->display_name.' is on leave for some of those dates.');
            }
        }

        $req = DB::transaction(function () use ($by, $e, $typeId, $s, $en, $half, $note, $days, $coverId, $path, $name, $self) {
            $e = Employee::lockForUpdate()->findOrFail($e->id);
            $self || $e = $this->emp($by, $e);
            if ($e->status !== 'active') {
                throw new ApiError('Only active employees can take leave.', 'BAD_STATE', 409);
            }
            $t = LeaveType::find($typeId);
            if (! $t || ! $t->is_active) {
                $this->fail('leave_type_id', 'Choose an active leave type.');
            }
            if (LeaveRequest::where('employee_id', $e->id)->whereIn('status', ['requested', 'approved'])->where('starts_on', '<=', $en)->where('ends_on', '>=', $s)->exists()) {
                $this->fail('starts_on', 'This person already has leave covering some of those dates.');
            }
            if (! $t->allow_negative && $this->balance($e->id, $t->id) - $this->pending($e->id, $t->id) < $days) {
                throw new ApiError('Not enough '.$t->name.' left: '.($this->balance($e->id, $t->id) - $this->pending($e->id, $t->id)).' day(s) available, '.$days.' asked.', 'BELOW_ZERO', 422);
            }
            $r = LeaveRequest::create(['employee_id' => $e->id, 'leave_type_id' => $t->id, 'starts_on' => $s, 'ends_on' => $en, 'half_day' => $half, 'days' => $days, 'note' => $note ? mb_substr(trim($note), 0, 255) : null, 'requested_by' => $by->id,
                'cover_employee_id' => $coverId, 'attachment_path' => $path, 'attachment_name' => $name]);
            $r->update(['number' => 'LV-'.str_pad((string) $r->id, 5, '0', STR_PAD_LEFT)]);
            $this->log($r, $by, 'requested', $note);
            Audit::record('leave.request', 'leave_request', $r->id, null, ['number' => $r->number, 'days' => $days, 'from' => $s, 'to' => $en]);

            return $r;
        });
        $emp = Employee::find($req->employee_id);
        \App\Services\Push\Notifier::needsDecision('leave.approve', null, $by->id, 'leave.requested', 'Leave to approve', ($emp?->display_name ?? 'Someone').' asked for '.$req->days.' day(s).', ['type' => 'leave', 'id' => $req->id],
            fn (User $u) => $emp && $this->hr->canSee($u, $emp) && ! ($emp->user_id && (int) $emp->user_id === $u->id));

        return $req;
    }

    public function act(User $by, LeaveRequest $r, string $action, ?string $reason = null): LeaveRequest
    {
        $move = self::MOVES[$action] ?? $this->fail('action', 'Unknown action.');
        $this->need($by, $action === 'cancel' ? 'hr.manage' : 'leave.approve');
        $reason = trim((string) $reason);
        if (in_array($action, ['reject', 'cancel'], true) && $reason === '') {
            $this->fail('reason', 'Give a reason.');
        }

        $r = DB::transaction(function () use ($by, $r, $action, $move, $reason) {
            $r = LeaveRequest::lockForUpdate()->findOrFail($r->id);
            $e = $this->emp($by, $r->employee_id);
            if ($action !== 'cancel') {
                $this->notSelf($by, $e);
            }
            if (! in_array($r->status, explode(',', $move[0]), true)) {
                throw new ApiError("Cannot $action a request that is {$r->status}.", 'BAD_STATE', 409);
            }
            $t = LeaveType::findOrFail($r->leave_type_id);
            $was = $r->status;
            if ($action === 'approve') {
                if (config('backoffice.hr.leave_require_recommendation') && ! $r->recommended_at) {
                    throw new ApiError('A line manager must recommend this request first.', 'NOT_RECOMMENDED', 422);
                }
                if (! $t->allow_negative && $this->balance($e->id, $t->id) < $r->days) {
                    throw new ApiError('The balance no longer covers this request.', 'BELOW_ZERO', 422);
                }
                LeaveLedger::create(['employee_id' => $e->id, 'leave_type_id' => $t->id, 'days' => -$r->days, 'kind' => 'taken', 'leave_request_id' => $r->id, 'effective_on' => $r->starts_on->format('Y-m-d'), 'reason' => $r->number, 'user_id' => $by->id]);
            }
            if ($action === 'cancel' && $was === 'approved') {
                $taken = LeaveLedger::where('leave_request_id', $r->id)->where('kind', 'taken')->first();
                if ($taken && ! LeaveLedger::where('reverses_id', $taken->id)->exists()) {
                    LeaveLedger::create(['employee_id' => $e->id, 'leave_type_id' => $t->id, 'days' => -$taken->days, 'kind' => 'reversal', 'leave_request_id' => $r->id, 'effective_on' => now()->toDateString(), 'reason' => 'Cancelled '.$r->number, 'user_id' => $by->id, 'reverses_id' => $taken->id]);
                }
            }
            $r->update(['status' => $move[1], 'status_reason' => $reason !== '' ? mb_substr($reason, 0, 255) : null, 'decided_by' => $by->id, 'decided_at' => now()]);
            Audit::record("leave.$action", 'leave_request', $r->id, ['status' => $was], ['status' => $move[1]], $reason ?: null);
            $this->log($r, $by, $move[1], $reason);

            return $r;
        });
        $this->tell($r, $by, $move[1], $reason);

        return $r;
    }

    /** A person asks for their own leave (staff app). Same checks, balances and approvers as HR entering it. */
    public function requestSelf(User $by, Employee $e, int $typeId, mixed $from, mixed $to, bool $half, ?string $note): LeaveRequest
    {
        if (! $e->user_id || (int) $e->user_id !== $by->id) {
            throw new ApiError('You can only ask for your own leave.', 'FORBIDDEN', 403);
        }

        return $this->request($by, $e, $typeId, $from, $to, $half, $note, null, null, true);
    }

    /** A person withdraws their own request while it is still waiting. */
    public function cancelOwn(User $by, LeaveRequest $r, ?string $reason = null): LeaveRequest
    {
        $e = Employee::findOrFail($r->employee_id);
        if (! $e->user_id || (int) $e->user_id !== $by->id) {
            throw new ApiError('You can only withdraw your own leave.', 'FORBIDDEN', 403);
        }
        $r = DB::transaction(function () use ($by, $r, $reason) {
            $r = LeaveRequest::lockForUpdate()->findOrFail($r->id);
            if ($r->status !== 'requested') {
                throw new ApiError('Only a request that is still waiting can be withdrawn. Ask HR to cancel approved leave.', 'BAD_STATE', 409);
            }
            $r->update(['status' => 'cancelled', 'status_reason' => mb_substr(trim((string) $reason) ?: 'Withdrawn by the employee', 0, 255), 'decided_by' => $by->id, 'decided_at' => now()]);
            Audit::record('leave.cancel', 'leave_request', $r->id, ['status' => 'requested'], ['status' => 'cancelled'], $reason ?: null);
            $this->log($r, $by, 'cancelled', $reason);

            return $r;
        });

        return $r;
    }

    /** A line manager (hr.manage) backs a waiting request; the approvers are told. Optional unless config leave_require_recommendation is on. */
    public function recommend(User $by, LeaveRequest $r, ?string $note = null): LeaveRequest
    {
        $this->need($by, 'hr.manage');
        $r = DB::transaction(function () use ($by, $r, $note) {
            $r = LeaveRequest::lockForUpdate()->findOrFail($r->id);
            $e = $this->emp($by, $r->employee_id);
            $this->notSelf($by, $e);
            if ($r->status !== 'requested') {
                throw new ApiError("Cannot recommend a request that is {$r->status}.", 'BAD_STATE', 409);
            }
            if ($r->recommended_at) {
                throw new ApiError('This request is already recommended.', 'BAD_STATE', 409);
            }
            $r->update(['recommended_by' => $by->id, 'recommended_at' => now()]);
            $this->log($r, $by, 'recommended', $note);
            Audit::record('leave.recommend', 'leave_request', $r->id, null, ['by' => $by->id]);

            return $r;
        });
        $emp = Employee::find($r->employee_id);
        \App\Services\Push\Notifier::needsDecision('leave.approve', null, $by->id, 'leave.recommended', 'Leave recommended', ($emp?->display_name ?? 'Someone').': '.$r->days.' day(s), recommended by '.$by->name.'.', ['type' => 'leave', 'id' => $r->id],
            fn (User $u) => $emp && $this->hr->canSee($u, $emp) && ! ($emp->user_id && (int) $emp->user_id === $u->id));

        return $r;
    }

    private function log(LeaveRequest $r, ?User $by, string $kind, ?string $note): void
    {
        \App\Models\LeaveEvent::create(['leave_request_id' => $r->id, 'user_id' => $by?->id, 'kind' => $kind, 'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null]);
    }

    /** The person who entered the request and the employee themselves hear the outcome. */
    private function tell(LeaveRequest $r, User $by, string $status, ?string $reason): void
    {
        $emp = Employee::find($r->employee_id);
        $text = ($emp?->display_name ?? 'Leave').': '.$r->number.' '.$status.' ('.$r->starts_on->format('j M').' to '.$r->ends_on->format('j M').')'.($reason ? ' — '.$reason : '');
        foreach (array_unique(array_filter([$r->requested_by, $emp?->user_id])) as $uid) {
            if ((int) $uid !== $by->id) {
                \App\Services\Push\Notifier::toUser((int) $uid, 'leave.'.$status, 'Leave '.$status, $text, ['type' => 'leave', 'id' => $r->id]);
            }
        }
        if ($emp?->email && $status !== 'cancelled') {
            try {
                \Illuminate\Support\Facades\Mail::to($emp->email)->send(new \App\Mail\StaffNoticeMail('Your leave request '.$r->number.' was '.$status, "Hello {$emp->first_name},\n\nYour leave request {$r->number} ({$r->starts_on->format('j M Y')} to {$r->ends_on->format('j M Y')}, {$r->days} day(s)) was $status".($reason ? ".\n\nNote: $reason" : '.')));
            } catch (\Throwable $e) {
                report($e);        // a failed email never undoes the decision
            }
        }
    }

    /**
     * Who else in the same department is off (or asked to be) on those dates, so the approver can see the clash.
     *
     * @return \Illuminate\Support\Collection<int, LeaveRequest>
     */
    public function clashes(LeaveRequest $r)
    {
        $e = Employee::find($r->employee_id);
        if (! $e || ! $e->department_id) {
            return collect();
        }

        return LeaveRequest::whereIn('status', ['requested', 'approved'])->where('id', '!=', $r->id)->where('starts_on', '<=', $r->ends_on->format('Y-m-d'))->where('ends_on', '>=', $r->starts_on->format('Y-m-d'))
            ->whereIn('employee_id', Employee::where('department_id', $e->department_id)->where('id', '!=', $e->id)->select('id'))->orderBy('starts_on')->get();
    }

    /**
     * Requests overlapping a month, for the people the user can see.
     *
     * @return \Illuminate\Support\Collection<int, LeaveRequest>
     */
    public function month(User $u, string $ym)
    {
        $from = Carbon::createFromFormat('Y-m-d', $ym.'-01')->startOfMonth();

        return LeaveRequest::whereIn('status', ['requested', 'approved'])->where('starts_on', '<=', $from->copy()->endOfMonth()->toDateString())->where('ends_on', '>=', $from->toDateString())
            ->whereIn('employee_id', $this->hr->scope($u)->select('employees.id'))->orderBy('starts_on')->get();
    }

    public function openAttachment(User $by, LeaveRequest $r): string
    {
        $this->need($by, 'hr.manage');
        $this->emp($by, $r->employee_id);
        if (! $r->attachment_path || ! \Illuminate\Support\Facades\Storage::disk('local')->exists($r->attachment_path)) {
            throw new ApiError('There is no file for that request.', 'NOT_FOUND', 404);
        }

        return \Illuminate\Support\Facades\Storage::disk('local')->path($r->attachment_path);
    }

    /** Is the employee on approved leave on this date? */
    public function onLeave(int $employeeId, string $date): bool
    {
        return LeaveRequest::where('employee_id', $employeeId)->where('status', 'approved')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->exists();
    }
}
