<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeDocument;
use App\Models\JobTitle;
use App\Models\Setting;
use App\Models\PosRoleTemplate;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Canonical;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * The employee record and who may sign in to the POS.
 *
 * Employment (this record) is kept apart from POS sign-in: the POS only ever receives a small staff profile (code, name, base role, permission
 * codes, PIN hash) for the sites a person is assigned to today. States are explicit: pending -> active -> suspended <-> active -> left, and a
 * leaver can be rehired only by an approver. A person has POS access only while active, inside their start/end dates, assigned to the site today,
 * on an active role template and holding a PIN. Leaving or suspending removes access at once; the next POS pull applies it.
 * Documents and their dates are restricted to people with hr.documents, and cannot be removed before their retention date.
 */
class HrService
{
    public const STATUSES = ['pending' => 'Pending', 'active' => 'Active', 'suspended' => 'Suspended', 'left' => 'Left'];
    public const DOC_TYPES = ['contract' => 'Contract', 'id' => 'ID or passport', 'permit' => 'Work permit', 'certificate' => 'Certificate', 'medical' => 'Medical or food-handler', 'health_cert' => 'Health certificate', 'test' => 'Staff test', 'other' => 'Other'];
    public const POS_ROLES = ['server' => 'Server', 'manager' => 'Manager'];

    /** action => [from states, to state, needs hr.approve] */
    public const MOVES = [
        'activate' => [['pending'], 'active', false],
        'suspend' => [['active'], 'suspended', false],
        'reinstate' => [['suspended'], 'active', false],
        'terminate' => [['pending', 'active', 'suspended'], 'left', false],
        'rehire' => [['left'], 'pending', true],
    ];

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

    private function today(): string
    {
        return now()->toDateString();
    }

    private function date(mixed $v, string $field, bool $required = false): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            $required && $this->fail($field, 'Enter the date.');

            return null;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            $this->fail($field, 'Dates look like 2026-12-31.');
        }

        return $v;
    }

    // ---------------------------------------------------------------- visibility

    /** Employees the user may see: anyone with an assignment (past, present or future) at one of the user's sites. All-sites users see everyone. */
    public function scope(User $u)
    {
        $q = Employee::query();
        if (($ids = $u->siteIds()) !== null) {
            $q->whereIn('employees.id', EmployeeAssignment::whereIn('site_id', $ids)->select('employee_id'));
        }

        return $q;
    }

    public function canSee(User $u, Employee $e): bool
    {
        return $this->scope($u)->whereKey($e->id)->exists();
    }

    private function mine(User $u, Employee $e): void
    {
        if (! $this->canSee($u, $e)) {
            throw new ApiError('That employee is not available to you.', 'FORBIDDEN', 403);
        }
    }

    /** Nobody changes their own access or status. */
    private function notSelf(User $u, Employee $e): void
    {
        if ($e->user_id && $e->user_id === $u->id) {
            throw new ApiError('You cannot do that to your own record.', 'SELF_APPROVAL', 403);
        }
    }

    // ---------------------------------------------------------------- set-up lists

    /** The next free department code: from 1001 upwards, and once 9999 is used, the lowest free one. */
    public function nextDepartmentCode(): string
    {
        $used = Department::pluck('code')->filter()->map(fn ($c) => (int) $c)->all();
        $n = max(1000, ...($used ?: [1000])) + 1;
        if ($n > 9999) {
            $n = 1;
            while (in_array($n, $used, true)) {
                $n++;
            }
        }

        return (string) $n;
    }

    /**
     * A department has a code of 1 to 4 digits. It is made for you (1001, 1002, ...) unless you type your own. It is the front of every employee number in
     * the department, so once someone has a number under it, it cannot change.
     */
    public function saveDepartment(User $by, ?Department $d, array $in): Department
    {
        $this->need($by, 'hr.manage');
        $code = trim((string) ($in['code'] ?? ''));
        $code = $code !== '' ? $code : ($d?->code ?? $this->nextDepartmentCode());
        if (! preg_match('/^[0-9]{1,4}$/', $code)) {
            $this->fail('code', 'The department code is 1 to 4 digits.');
        }
        if (Department::where('code', $code)->when($d, fn ($q) => $q->where('id', '!=', $d->id))->exists()) {
            $this->fail('code', 'Another department already has that code.');
        }
        if ($d && $d->code !== null && $d->code !== $code && Employee::where('number', 'like', $d->code.'-%')->exists()) {
            $this->fail('code', 'Employees already have numbers starting '.$d->code.'-, so this code cannot change.');
        }
        $row = $this->saveNamed($by, $d, new Department, $in, 'department');
        $row->update(['code' => $code]);

        return $row;
    }

    /** 1001-1, 1001-2 ... : the department code and the next number in that department. A person with no department keeps the plain EMP-00001 style. */
    public function nextEmployeeNumber(?int $departmentId, int $fallbackId): string
    {
        $code = $departmentId ? Department::whereKey($departmentId)->value('code') : null;
        if (! $code) {
            return 'EMP-'.str_pad((string) $fallbackId, 5, '0', STR_PAD_LEFT);
        }
        $max = 0;
        foreach (Employee::where('number', 'like', $code.'-%')->pluck('number') as $n) {
            if (preg_match('/^'.preg_quote($code, '/').'-(\d+)$/', $n, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return $code.'-'.($max + 1);
    }

    public function saveTitle(User $by, ?JobTitle $t, array $in): JobTitle
    {
        $title = $this->saveNamed($by, $t, new JobTitle, $in, 'job_title');
        if (array_key_exists('pos_home', $in) || array_key_exists('pos_role_template_id', $in) || array_key_exists('pos_menu_present', $in)) {
            $this->saveTitleRights($by, $title, $in);
        }

        return $title;
    }

    /** Who may settle bills at the till: one cashier per shift by default; the Back Office can allow more, and lets managers settle too. */
    public function saveSettlement(User $by, array $in): void
    {
        $this->need($by, 'hr.approve');
        Setting::put('pos_multi_cashier', filter_var($in['multi'] ?? false, FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
        Setting::put('pos_managers_settle', filter_var($in['managers'] ?? false, FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
        Audit::record('pos.settlement', 'setting', 0, null, ['multi' => Setting::get('pos_multi_cashier'), 'managers' => Setting::get('pos_managers_settle')]);
    }

    public function restoreBase(User $by): int
    {
        $this->need($by, 'hr.approve');

        return BaseDesignations::ensure();
    }

    /** What a designation gives at the till: default rights, the opening screen, and the advanced-menu buttons. Approvers only: it hands out rights. */
    /**
     * The till's advanced menu for a designation, one click at a time. $what: a button id, a section name (Team, Guests, Service, Payment, Bottom bar),
     * "all" (the full menu, as far as the rights allow) or "home:<screen>". Personal page always stays.
     *
     * @return array{menu: list<string>|null, home: string}
     */
    public function setMenu(User $by, JobTitle $title, string $what, ?bool $on = null): array
    {
        $this->need($by, 'hr.approve');
        $title = JobTitle::lockForUpdate()->findOrFail($title->id);
        $before = $title->only(['pos_home', 'pos_menu']);
        $all = array_keys(BaseDesignations::MENU);
        if (str_starts_with($what, 'home:')) {
            $home = substr($what, 5);
            isset(BaseDesignations::HOMES[$home]) || $this->fail('home', 'Choose the screen the till opens on.');
            $title->update(['pos_home' => $home]);
        } elseif ($what === 'all') {
            $title->update(['pos_menu' => null]);
        } elseif ($what === 'limit') {   // limited to the Team section; the rest is then added click by click
            $title->update(['pos_menu' => array_keys(BaseDesignations::MENU_SECTIONS['Team'])]);
        } else {
            $ids = isset(BaseDesignations::MENU_SECTIONS[$what]) ? array_keys(BaseDesignations::MENU_SECTIONS[$what]) : (isset(BaseDesignations::MENU[$what]) ? [$what] : $this->fail('id', 'Unknown button.'));
            $cur = is_array($title->pos_menu) ? array_values(array_intersect($all, $title->pos_menu)) : $all;   // "everything" becomes an explicit list the first time one button is switched off
            $cur = $on ? array_values(array_unique(array_merge($cur, $ids))) : array_values(array_diff($cur, $ids));
            $cur = array_values(array_unique(array_merge(['team.personal_page'], $cur)));
            sort($cur);
            $title->update(['pos_menu' => count(array_diff($all, $cur)) === 0 ? null : $cur]);
        }
        Audit::record('job_title.pos_menu', 'job_title', $title->id, $before, $title->only(['pos_home', 'pos_menu']));

        return ['menu' => $title->pos_menu, 'home' => $title->pos_home ?: 'menu'];
    }

    private function saveTitleRights(User $by, JobTitle $title, array $in): void
    {
        $this->need($by, 'hr.approve');
        $tplId = ($in['pos_role_template_id'] ?? '') === '' ? null : (int) $in['pos_role_template_id'];
        if ($tplId && ! PosRoleTemplate::whereKey($tplId)->exists()) {
            $this->fail('pos_role_template_id', 'Choose a till role from the list.');
        }
        $home = (string) ($in['pos_home'] ?? 'menu');
        if (! isset(BaseDesignations::HOMES[$home])) {
            $this->fail('pos_home', 'Choose the screen the till opens on.');
        }
        $menu = null;
        if (($in['pos_menu_mode'] ?? 'all') === 'limited') {
            $menu = array_values(array_intersect(array_keys(BaseDesignations::MENU), array_map('strval', (array) ($in['pos_menu'] ?? []))));
            $menu = array_values(array_unique(array_merge(['team.personal_page'], $menu)));   // everyone keeps their personal page
        }
        $before = $title->only(['pos_role_template_id', 'pos_home', 'pos_menu']);
        $title->update(['pos_role_template_id' => $tplId, 'pos_home' => $home, 'pos_menu' => $menu]);
        Audit::record('job_title.pos_rights', 'job_title', $title->id, $before, $title->only(['pos_role_template_id', 'pos_home', 'pos_menu']));
    }

    private function saveNamed(User $by, $row, $blank, array $in, string $what)
    {
        $this->need($by, 'hr.manage');
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $this->fail('name', 'Enter a name (up to 80 characters).');
        }
        if ($blank::where('name', $name)->when($row, fn ($q) => $q->where('id', '!=', $row->id))->exists()) {
            $this->fail('name', 'That name already exists.');
        }
        $data = ['name' => $name, 'is_active' => ! array_key_exists('is_active', $in) || filter_var($in['is_active'], FILTER_VALIDATE_BOOLEAN)];
        $before = $row?->only(['name', 'is_active']);
        $row = $row ? tap($row)->update($data) : $blank::create($data);
        Audit::record("$what.".($before ? 'update' : 'create'), $what, $row->id, $before, $data);

        return $row;
    }

    /** Role templates carry POS permissions, so only approvers change them. */
    public function saveTemplate(User $by, ?PosRoleTemplate $t, array $in): PosRoleTemplate
    {
        $this->need($by, 'hr.approve');
        if ($t?->is_system) {
            $this->fail('code', 'The Owner role always holds every permission and cannot be changed.');
        }
        $code = strtolower(trim((string) ($in['code'] ?? '')));
        if ($code === PosPermissions::OWNER_CODE && ! $t) {
            $this->fail('code', 'That code is kept for the Owner role.');
        }
        if (! preg_match('/^[a-z0-9_-]{2,40}$/', $code)) {
            $this->fail('code', 'The code is 2 to 40 letters, digits, dashes or underscores.');
        }
        if (PosRoleTemplate::where('code', $code)->when($t, fn ($q) => $q->where('id', '!=', $t->id))->exists()) {
            $this->fail('code', 'That code already exists.');
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $this->fail('name', 'Enter a name.');
        }
        if (! isset(self::POS_ROLES[$in['pos_role'] ?? ''])) {
            $this->fail('pos_role', 'Choose a base POS role.');
        }
        $perms = array_values(array_unique(array_map('strval', (array) ($in['permissions'] ?? []))));
        if ($bad = array_diff($perms, array_keys(config('backoffice.pos_permissions')))) {
            $this->fail('permissions', 'Unknown POS permission: '.implode(', ', array_slice($bad, 0, 3)).'.');
        }
        sort($perms);
        $denied = array_values(array_diff((array) ($t?->denied ?? []), $perms));   // a permission cannot be both permitted and forbidden
        $data = ['code' => $code, 'name' => $name, 'pos_role' => $in['pos_role'], 'permissions' => $perms, 'denied' => $denied, 'is_active' => ! array_key_exists('is_active', $in) || filter_var($in['is_active'], FILTER_VALIDATE_BOOLEAN)];
        $before = $t?->only(['code', 'name', 'pos_role', 'permissions', 'denied', 'is_active']);
        $t = $t ? tap($t)->update($data) : PosRoleTemplate::create($data);
        Audit::record('pos_template.'.($before ? 'update' : 'create'), 'pos_role_template', $t->id, $before, $data);

        return $t;
    }

    // ---------------------------------------------------------------- employees

    private function managerChain(?int $managerId, ?int $self): void
    {
        $seen = [];
        while ($managerId) {
            if ($managerId === $self || isset($seen[$managerId])) {
                $this->fail('manager_id', 'That would make someone their own manager.');
            }
            $seen[$managerId] = true;
            $managerId = Employee::whereKey($managerId)->value('manager_id');
        }
    }

    /** Create (with a first site) or change an employee's details. Status, access and PIN have their own actions. */
    public function save(User $by, ?Employee $e, array $in): Employee
    {
        $this->need($by, 'hr.manage');
        $first = trim((string) ($in['first_name'] ?? ''));
        $last = trim((string) ($in['last_name'] ?? ''));
        if ($first === '' || $last === '' || mb_strlen($first) > 60 || mb_strlen($last) > 60) {
            $this->fail('first_name', 'Enter the first and last name.');
        }
        $display = trim((string) ($in['display_name'] ?? '')) ?: "$first $last";
        if (mb_strlen($display) > 80) {
            $this->fail('display_name', 'The display name is up to 80 characters.');
        }
        if (Employee::whereRaw('lower(display_name) = ?', [mb_strtolower($display)])->when($e, fn ($q) => $q->where('id', '!=', $e->id))->exists()) {
            $this->fail('display_name', 'Another employee already has that display name; the POS tells people apart by it.');
        }
        $email = trim((string) ($in['email'] ?? ''));
        if ($email !== '' && (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150)) {
            $this->fail('email', 'Enter a valid email address.');
        }
        $phone = trim((string) ($in['phone'] ?? ''));
        if (mb_strlen($phone) > 40) {
            $this->fail('phone', 'The phone number is too long.');
        }
        $start = $this->date($in['start_date'] ?? null, 'start_date');
        $end = $this->date($in['end_date'] ?? null, 'end_date');
        if ($start && $end && $end < $start) {
            $this->fail('end_date', 'The end date cannot be before the start date.');
        }
        $ids = fn ($k, $model) => ($in[$k] ?? '') === '' ? null : ($model::whereKey((int) $in[$k])->exists() ? (int) $in[$k] : $this->fail($k, 'Choose from the list.'));
        $title = $ids('job_title_id', JobTitle::class);
        $dept = $ids('department_id', Department::class);
        $mgr = $ids('manager_id', Employee::class);
        $this->managerChain($mgr, $e?->id);
        if ($mgr && ! $this->canSee($by, Employee::findOrFail($mgr))) {
            $this->fail('manager_id', 'Choose a manager you can see.');
        }
        $uid = ($in['user_id'] ?? '') === '' ? null : (int) $in['user_id'];
        if ($uid && (! User::whereKey($uid)->exists() || Employee::where('user_id', $uid)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->exists())) {
            $this->fail('user_id', 'Choose a back-office user that is not linked to another employee.');
        }
        $siteId = null;
        if (! $e) {
            $siteId = (int) ($in['site_id'] ?? 0);
            if (! Site::whereKey($siteId)->exists() || ! $by->canSeeSite($siteId)) {
                $this->fail('site_id', 'Choose the site this person starts at (one you can manage).');
            }
        }
        $data = ['first_name' => $first, 'last_name' => $last, 'display_name' => $display, 'email' => $email ?: null, 'phone' => $phone ?: null, 'job_title_id' => $title, 'department_id' => $dept,
            'manager_id' => $mgr, 'user_id' => $uid, 'start_date' => $start, 'end_date' => $end];

        return DB::transaction(function () use ($by, $e, $data, $siteId, $title, $start) {
            if ($e) {
                $this->mine($by, $e);
                $before = $e->only(array_keys($data));
                $oldTitle = $e->job_title_id;
                $e->update($data);
                $this->followTitle($by, $e, $oldTitle);
                Audit::record('employee.update', 'employee', $e->id, $before, $data);

                return $e;
            }
            $e = Employee::create($data + ['status' => 'pending']);
            $e->update(['number' => $this->nextEmployeeNumber($data['department_id'], $e->id)]);
            $this->followTitle($by, $e, null);
            EmployeeAssignment::create(['employee_id' => $e->id, 'site_id' => $siteId, 'job_title_id' => $title, 'is_primary' => true, 'starts_on' => $start ?: $this->today()]);
            Audit::record('employee.create', 'employee', $e->id, null, ['number' => $e->number, 'name' => $data['display_name'], 'site' => $siteId], null, $siteId);

            return $e;
        });
    }

    /**
     * A designation carries default till rights. A person with no till role of their own, or still on the previous designation's default, takes the new
     * designation's. A manager-level role is only handed out by an approver, like any other manager-level change.
     */
    private function followTitle(User $by, Employee $e, ?int $oldTitleId): void
    {
        if (! $e->job_title_id) {
            return;
        }
        $new = JobTitle::whereKey($e->job_title_id)->value('pos_role_template_id');
        $old = $oldTitleId ? JobTitle::whereKey($oldTitleId)->value('pos_role_template_id') : null;
        if (! $new || ($e->pos_role_template_id && (int) $e->pos_role_template_id !== (int) $old) || (int) $e->pos_role_template_id === (int) $new) {
            return;
        }
        $t = PosRoleTemplate::find($new);
        if (! $t || ($t->pos_role === 'manager' && ! $by->allows('hr.approve'))) {
            return;
        }
        $e->update(['pos_role_template_id' => $t->id]);
        Audit::record('employee.pos_template', 'employee', $e->id, ['template' => $old], ['template' => $t->id], 'Followed the designation');
    }

    // ---------------------------------------------------------------- assignments (movers)

    public function assign(User $by, Employee $e, int $siteId, mixed $startsOn, mixed $endsOn, mixed $titleId, bool $primary): EmployeeAssignment
    {
        $this->need($by, 'hr.manage');
        $start = $this->date($startsOn, 'starts_on', true);
        $end = $this->date($endsOn, 'ends_on');
        if ($end && $end < $start) {
            $this->fail('ends_on', 'The end date cannot be before the start.');
        }
        if (! Site::whereKey($siteId)->exists() || ! $by->canSeeSite($siteId)) {
            $this->fail('site_id', 'Choose a site you can manage.');
        }
        $title = ($titleId ?? '') === '' ? null : (JobTitle::whereKey((int) $titleId)->exists() ? (int) $titleId : $this->fail('job_title_id', 'Choose from the list.'));

        return DB::transaction(function () use ($by, $e, $siteId, $start, $end, $title, $primary) {
            $e = Employee::lockForUpdate()->findOrFail($e->id);
            $this->mine($by, $e);
            $this->notSelf($by, $e);
            if ($e->status === 'left') {
                throw new ApiError('A leaver cannot be assigned; rehire first.', 'BAD_STATE', 409);
            }
            $clash = EmployeeAssignment::where('employee_id', $e->id)->where('site_id', $siteId)
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $start))
                ->when($end, fn ($q) => $q->where('starts_on', '<=', $end))->exists();
            if ($clash) {
                $this->fail('starts_on', 'This person already has an assignment at that site covering those dates; end it first.');
            }
            if ($primary) {
                EmployeeAssignment::where('employee_id', $e->id)->update(['is_primary' => false]);
            }
            $a = EmployeeAssignment::create(['employee_id' => $e->id, 'site_id' => $siteId, 'job_title_id' => $title, 'is_primary' => $primary, 'starts_on' => $start, 'ends_on' => $end]);
            Audit::record('employee.assign', 'employee', $e->id, null, ['site' => $siteId, 'from' => $start, 'to' => $end], null, $siteId);

            return $a;
        });
    }

    public function endAssignment(User $by, EmployeeAssignment $a, mixed $on, string $reason): EmployeeAssignment
    {
        $this->need($by, 'hr.manage');
        $date = $this->date($on, 'ends_on', true);
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $a, $date, $reason) {
            $a = EmployeeAssignment::lockForUpdate()->findOrFail($a->id);
            $e = Employee::findOrFail($a->employee_id);
            $this->mine($by, $e);
            $this->notSelf($by, $e);
            if (! $by->canSeeSite($a->site_id)) {
                throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            }
            if ($date < $a->starts_on->format('Y-m-d')) {
                $this->fail('ends_on', 'The end date cannot be before the start.');
            }
            $before = ['ends_on' => $a->ends_on?->format('Y-m-d')];
            $a->update(['ends_on' => $date]);
            Audit::record('employee.assignment_end', 'employee', $e->id, $before, ['ends_on' => $date, 'site' => $a->site_id], $reason, $a->site_id);

            return $a;
        });
    }

    // ---------------------------------------------------------------- lifecycle

    public function act(User $by, Employee $e, string $action, ?string $reason = null, mixed $endDate = null): Employee
    {
        $this->need($by, 'hr.manage');
        $move = self::MOVES[$action] ?? $this->fail('action', 'Unknown action.');
        if ($move[2]) {
            $this->need($by, 'hr.approve');
        }
        $reason = trim((string) $reason);
        if (in_array($action, ['suspend', 'terminate', 'rehire'], true) && $reason === '') {
            $this->fail('reason', 'Give a reason.');
        }
        $end = $action === 'terminate' ? ($this->date($endDate, 'end_date') ?? $this->today()) : null;

        return DB::transaction(function () use ($by, $e, $action, $move, $reason, $end) {
            $e = Employee::lockForUpdate()->findOrFail($e->id);
            $this->mine($by, $e);
            $this->notSelf($by, $e);
            if (! in_array($e->status, $move[0], true)) {
                throw new ApiError("Cannot $action an employee who is {$e->status}.", 'BAD_STATE', 409);
            }
            if ($action === 'activate') {
                if (! $e->job_title_id) {
                    $this->fail('job_title_id', 'Set a job title before activating.');
                }
                if (! EmployeeAssignment::where('employee_id', $e->id)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $this->today()))->exists()) {
                    $this->fail('site_id', 'Assign the person to a site first.');
                }
            }
            $before = ['status' => $e->status];
            $patch = ['status' => $move[1], 'status_reason' => $reason !== '' ? mb_substr($reason, 0, 255) : null];
            if ($action === 'terminate') {
                $patch += ['end_date' => $end, 'pin_hash' => null, 'pin_lookup' => null, 'pin_set_at' => null];
                EmployeeAssignment::where('employee_id', $e->id)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>', $end))->update(['ends_on' => $end]);
                EmployeeAssignment::where('employee_id', $e->id)->where('starts_on', '>', $end)->delete();
            }
            if ($action === 'rehire') {
                $patch += ['end_date' => null];
            }
            $e->update($patch);
            Audit::record("employee.$action", 'employee', $e->id, $before, ['status' => $move[1]] + ($end ? ['end_date' => $end] : []), $reason ?: null);
            app(HouseAccounts::class)->followStatus($e->refresh(), $action, $by);   // their staff house accounts switch off (and back on after a suspension)

            return $e;
        });
    }

    // ---------------------------------------------------------------- POS access

    /** Hand a person a POS role template. A manager-level template needs an approver. */
    public function setTemplate(User $by, Employee $e, ?int $templateId, ?string $reason = null): Employee
    {
        $this->need($by, 'hr.manage');
        $t = null;
        if ($templateId) {
            $t = PosRoleTemplate::find($templateId);
            if (! $t || ! $t->is_active) {
                $this->fail('template', 'Choose an active role template.');
            }
            if ($t->pos_role === 'manager') {
                $this->need($by, 'hr.approve');
            }
        }

        return DB::transaction(function () use ($by, $e, $t, $reason) {
            $e = Employee::lockForUpdate()->findOrFail($e->id);
            $this->mine($by, $e);
            $this->notSelf($by, $e);
            if ($e->status === 'left') {
                throw new ApiError('A leaver has no POS access.', 'BAD_STATE', 409);
            }
            $before = ['template' => $e->pos_role_template_id];
            $e->update(['pos_role_template_id' => $t?->id]);
            Audit::record('employee.pos_template', 'employee', $e->id, $before, ['template' => $t?->id], $reason);

            return $e;
        });
    }

    private function pinLength(): int
    {
        return max(4, min(8, (int) config('backoffice.hr.pin_length', 4)));
    }

    private function lookup(string $pin): string
    {
        return hash_hmac('sha256', $pin, (string) config('app.key'));
    }

    /** A new random PIN, unique across staff. Returned once; only hashes are kept. */
    public function issuePin(User $by, Employee $e): string
    {
        $this->need($by, 'hr.manage');

        return DB::transaction(function () use ($by, $e) {
            $e = Employee::lockForUpdate()->findOrFail($e->id);
            $this->mine($by, $e);
            $this->notSelf($by, $e);
            if ($e->status === 'left') {
                throw new ApiError('A leaver cannot have a PIN.', 'BAD_STATE', 409);
            }
            $len = $this->pinLength();
            for ($i = 0; $i < 60; $i++) {
                $pin = str_pad((string) random_int(0, (10 ** $len) - 1), $len, '0', STR_PAD_LEFT);
                if (preg_match('/^(\d)\1+$/', $pin) || in_array($pin, ['1234', '12345', '123456', '4321', '0123'], true)) {
                    continue;   // no 1111 or 1234
                }
                if (! Employee::where('pin_lookup', $this->lookup($pin))->exists()) {
                    $e->update(['pin_hash' => Hash::driver('bcrypt')->make($pin), 'pin_lookup' => $this->lookup($pin), 'pin_set_at' => now()]);
                    Audit::record('employee.pin_issue', 'employee', $e->id, null, ['pin_set_at' => now()->toIso8601String()]);

                    return $pin;
                }
            }
            throw new ApiError('No free PIN of that length is left; raise the PIN length.', 'PIN_SPACE', 409);
        });
    }

    public function revokePin(User $by, Employee $e, string $reason): Employee
    {
        $this->need($by, 'hr.manage');
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $e, $reason) {
            $e = Employee::lockForUpdate()->findOrFail($e->id);
            $this->mine($by, $e);
            $this->notSelf($by, $e);
            $e->update(['pin_hash' => null, 'pin_lookup' => null, 'pin_set_at' => null]);
            Audit::record('employee.pin_revoke', 'employee', $e->id, null, null, $reason);

            return $e;
        });
    }

    /** @return list<string> what stops this person signing in at the site today (empty = may sign in) */
    public function accessBlockers(Employee $e, ?int $siteId = null): array
    {
        $today = $this->today();
        $why = [];
        if ($e->status !== 'active') {
            $why[] = 'Status is '.$e->status;
        }
        if ($e->start_date && $e->start_date->format('Y-m-d') > $today) {
            $why[] = 'Has not started yet';
        }
        if ($e->end_date && $e->end_date->format('Y-m-d') < $today) {
            $why[] = 'End date has passed';
        }
        $t = BaseDesignations::templateFor($e);
        if (! $t) {
            $why[] = 'No POS role template';
        } elseif (! $t->is_active) {
            $why[] = 'Role template is switched off';
        }
        if (! $e->pin_hash) {
            $why[] = 'No PIN';
        }
        $a = EmployeeAssignment::where('employee_id', $e->id)->where('starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))->exists();
        if (! $a) {
            $why[] = $siteId ? 'Not assigned to this site today' : 'Not assigned to any site today';
        }

        return $why;
    }

    /**
     * The staff list a POS pulls: everyone assigned to the site (today or in the past 400 days, so revocations are explicit) with whether they may sign in.
     *
     * @return array{checksum: string, staff: list<array<string, mixed>>}
     */
    public function feedFor(Site $site): array
    {
        \App\Services\DefaultAdmin::ensure();   // a freshly connected till always receives the System Admin
        $today = $this->today();
        $ids = EmployeeAssignment::where('site_id', $site->id)->where('starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', now()->subDays(400)->toDateString()))->pluck('employee_id')->unique();
        \App\Services\PosPermissions::ensureOwner();
        $tpl = PosRoleTemplate::all()->keyBy('id');
        $depts = \App\Models\Department::all()->keyBy('id');
        $dept = fn ($id) => ($d = $depts[$id] ?? null) ? ['code' => (string) $d->code, 'name' => $d->name] : null;
        $staff = [];
        foreach (Employee::whereIn('id', $ids)->orderBy('id')->get() as $e) {
            $t = ($e->pos_role_template_id ? ($tpl[$e->pos_role_template_id] ?? null) : null) ?? BaseDesignations::templateFor($e);
            $ok = ! $this->accessBlockers($e, $site->id);
            $screen = BaseDesignations::screenFor($e);
            $staff[] = ['code' => $e->number, 'name' => $e->display_name, 'role' => $t?->pos_role ?? 'server', 'permissions' => $ok ? PosPermissions::effective('employee', $e->id, $t) : [], 'pin_hash' => $ok ? $e->pin_hash : null, 'is_active' => $ok, 'department' => $dept($e->department_id),
                'home' => $screen['home'], 'menu' => $screen['menu'], 'team' => app(WaiterTeamService::class)->forEmployee($e->id),
                'settle_extra' => $ok && Setting::get('pos_multi_cashier') === '1',
                'settle_override' => $ok && Setting::get('pos_managers_settle') !== '0' && ($t?->pos_role === 'manager')];
        }

        // Back Office users who may sign in at a till (the default Admin, and anyone created with POS access): a PIN, and for Admin-style
        // accounts also the username and password hash so they sign in with the same credentials as in the Back Office.
        // An Owner (and so the System Admin) holds every till permission; anyone else gets their role template plus their own settings.
        foreach (User::where('pos_access', true)->orderBy('id')->get() as $u) {
            if (! $u->canSeeSite($site->id)) {
                continue;
            }
            $t = $u->pos_role_template_id ? ($tpl[$u->pos_role_template_id] ?? null) : null;
            $ok = $u->is_active && ($u->pos_pin_hash || $u->pos_login);
            $owner = $u->role === 'owner';
            $perms = $owner ? PosPermissions::allCodes() : PosPermissions::effective('user', $u->id, $t, false, $t === null);   // no template = everything a manager can do
            $staff[] = ['code' => 'USR-'.$u->id, 'name' => $u->name, 'role' => $owner ? 'manager' : ($t?->pos_role ?? 'manager'), 'permissions' => $ok ? array_values($perms) : [],
                'pin_hash' => $ok ? $u->pos_pin_hash : null, 'is_active' => $ok, 'department' => $dept($u->department_id),
                'username' => $u->pos_login ? $u->username : null, 'password_hash' => $ok && $u->pos_login ? $u->password : null, 'attendance_exempt' => (bool) $u->pos_login];
        }

        return ['checksum' => Canonical::checksum($staff), 'staff' => $staff];
    }

    // ---------------------------------------------------------------- documents

    public function addDocument(User $by, Employee $e, array $in, ?UploadedFile $file): EmployeeDocument
    {
        $this->need($by, 'hr.documents');
        $this->mine($by, $e);
        if (! empty($in['kind_id']) && ($k = \App\Models\ComplianceKind::find((int) $in['kind_id']))) {
            $in['type'] = $k->doc_type;       // a tracked kind decides the type
        }
        if (! isset(self::DOC_TYPES[$in['type'] ?? ''])) {
            $this->fail('type', 'Choose the document type.');
        }
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 120) {
            $this->fail('title', 'Enter a title.');
        }
        $issued = $this->date($in['issued_on'] ?? null, 'issued_on');
        $expires = $this->date($in['expires_on'] ?? null, 'expires_on');
        $kind = null;
        if (! empty($in['kind_id'])) {
            $kind = \App\Models\ComplianceKind::find((int) $in['kind_id']) ?? $this->fail('kind_id', 'Choose what is being tracked.');
            $in['type'] = $kind->doc_type;
            if (! $expires && $issued && $kind->validity_days) {
                $expires = \Illuminate\Support\Carbon::parse($issued)->addDays($kind->validity_days)->toDateString();   // the kind's usual validity, when no expiry was typed
            }
        }
        $result = ($in['result'] ?? '') !== '' ? (in_array($in['result'], ['pass', 'fail', 'pending'], true) ? $in['result'] : $this->fail('result', 'Result is pass, fail or pending.')) : null;
        $retain = $this->date($in['retain_until'] ?? null, 'retain_until');
        if ($issued && $expires && $expires < $issued) {
            $this->fail('expires_on', 'The expiry cannot be before the issue date.');
        }
        $path = null;
        $name = null;
        if ($file) {
            if (! $file->isValid() || $file->getSize() > 5_000_000 || ! in_array(strtolower($file->getClientOriginalExtension()), ['pdf', 'jpg', 'jpeg', 'png'], true)) {
                $this->fail('file', 'Attach a PDF, JPG or PNG up to 5 MB.');
            }
            $name = mb_substr(preg_replace('/[^A-Za-z0-9._ -]/', '_', $file->getClientOriginalName()), 0, 190);
            $path = $file->storeAs("hr/{$e->id}", bin2hex(random_bytes(8)).'.'.strtolower($file->getClientOriginalExtension()), 'local');
        }

        return DB::transaction(function () use ($by, $e, $in, $title, $issued, $expires, $retain, $path, $name, $kind, $result) {
            $d = EmployeeDocument::create(['employee_id' => $e->id, 'type' => $in['type'], 'kind_id' => $kind?->id, 'result' => $result, 'issuer' => ($in['issuer'] ?? '') !== '' ? mb_substr(trim($in['issuer']), 0, 120) : null, 'title' => $title, 'reference' => ($in['reference'] ?? '') !== '' ? mb_substr(trim($in['reference']), 0, 80) : null,
                'issued_on' => $issued, 'expires_on' => $expires, 'retain_until' => $retain, 'file_path' => $path, 'file_name' => $name, 'added_by' => $by->id]);
            Audit::record('employee.document_add', 'employee', $e->id, null, ['document' => $d->id, 'type' => $d->type, 'expires_on' => $expires]);

            return $d;
        });
    }

    /** Opening a document's file is logged. */
    public function openDocument(User $by, EmployeeDocument $d): string
    {
        $this->need($by, 'hr.documents');
        $this->mine($by, Employee::findOrFail($d->employee_id));
        if ($d->removed_at || ! $d->file_path || ! Storage::disk('local')->exists($d->file_path)) {
            throw new ApiError('There is no file for that document.', 'NOT_FOUND', 404);
        }
        Audit::record('employee.document_view', 'employee', $d->employee_id, null, ['document' => $d->id]);

        return Storage::disk('local')->path($d->file_path);
    }

    public function removeDocument(User $by, EmployeeDocument $d, string $reason): EmployeeDocument
    {
        $this->need($by, 'hr.documents');
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $d, $reason) {
            $d = EmployeeDocument::lockForUpdate()->findOrFail($d->id);
            $this->mine($by, Employee::findOrFail($d->employee_id));
            if ($d->removed_at) {
                throw new ApiError('That document is already removed.', 'BAD_STATE', 409);
            }
            if ($d->retain_until && $d->retain_until->format('Y-m-d') > $this->today()) {
                throw new ApiError('This document must be kept until '.$d->retain_until->format('Y-m-d').'.', 'RETAINED', 409);
            }
            $d->update(['removed_at' => now(), 'removed_reason' => mb_substr(trim($reason), 0, 255)]);
            if ($d->file_path) {
                Storage::disk('local')->delete($d->file_path);
                $d->update(['file_path' => null]);
            }
            Audit::record('employee.document_remove', 'employee', $d->employee_id, null, ['document' => $d->id], $reason);

            return $d;
        });
    }

    /** Documents that have expired or expire within $days, for people the user can see who have not left. */
    public function expiring(User $u, ?int $days = null)
    {
        $this->need($u, 'hr.documents');
        $days ??= (int) config('backoffice.hr.doc_warn_days', 30);

        return EmployeeDocument::whereNull('removed_at')->whereNotNull('expires_on')->where('expires_on', '<=', now()->addDays($days)->toDateString())
            ->whereIn('employee_id', $this->scope($u)->where('status', '!=', 'left')->select('employees.id'))->orderBy('expires_on')->get();
    }
}
