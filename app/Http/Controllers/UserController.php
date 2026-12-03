<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index()
    {
        return view('users.index', ['users' => User::with('sites')->where('email', '!=', \App\Services\SupportAccess::EMAIL)->orderBy('name')->get()]);
    }

    public function create()
    {
        return view('users.form', ['user' => null, 'sites' => Site::orderBy('name')->get(), 'templates' => \App\Models\PosRoleTemplate::where('is_active', true)->orderBy('name')->get(), 'departments' => \App\Models\Department::where('is_active', true)->orderBy('name')->get()]);
    }

    public function store(Request $r)
    {
        $in = $r->validate($this->rules(null) + ['password' => ['required', 'string', 'min:10']]);
        $this->guardRole($r, $in['role'], null);
        $access = $this->access($r, $in, null);
        $u = User::create(['name' => $in['name'], 'email' => $in['email'], 'password' => $in['password'], 'role' => $in['role'], 'all_sites' => $r->boolean('all_sites'), 'is_active' => true, 'department_id' => $in['department_id'] ?? null] + $access);
        $u->sites()->sync($r->boolean('all_sites') ? [] : ($in['sites'] ?? []));
        Audit::record('user.created', 'user', $u->email, null, ['role' => $u->role, 'all_sites' => $u->all_sites, 'bo_access' => $u->bo_access, 'pos_access' => $u->pos_access]);

        return redirect()->route('users.index')->with('ok', 'User created.');
    }

    public function edit(User $user)
    {
        abort_if($user->email === \App\Services\SupportAccess::EMAIL, 404);
        return view('users.form', ['user' => $user, 'sites' => Site::orderBy('name')->get(), 'templates' => \App\Models\PosRoleTemplate::where('is_active', true)->orderBy('name')->get(), 'departments' => \App\Models\Department::where('is_active', true)->orderBy('name')->get()]);
    }

    public function update(Request $r, User $user)
    {
        abort_if($user->email === \App\Services\SupportAccess::EMAIL, 404);
        $in = $r->validate($this->rules($user) + ['password' => ['nullable', 'string', 'min:10']]);
        // The System Admin is always there and always able to sign in (it is what signs in at a freshly connected till).
        if (\App\Services\DefaultAdmin::isSystem($user) && ($in['role'] !== 'owner' || ! $r->boolean('is_active') || ! $r->boolean('all_sites'))) {
            return back()->withErrors(['role' => 'The System Admin stays an active owner with access to every site.'])->withInput();
        }
        // Never lock the last owner out.
        if (($in['role'] !== 'owner' || ! $r->boolean('is_active')) && $user->role === 'owner' && User::where('role', 'owner')->where('is_active', true)->where('id', '!=', $user->id)->doesntExist()) {
            return back()->withErrors(['role' => 'There must be at least one active owner.']);
        }
        $this->guardRole($r, $in['role'], $user);
        $before = $user->only(['role', 'all_sites', 'is_active', 'bo_access', 'pos_access']);
        $access = $this->access($r, $in, $user);
        if (! $access['bo_access'] && $user->role === 'owner' && User::where('role', 'owner')->where('is_active', true)->where('bo_access', true)->where('id', '!=', $user->id)->doesntExist()) {
            return back()->withErrors(['access' => 'At least one active owner must be able to sign in to the Back Office.'])->withInput();
        }
        $user->fill(['name' => $in['name'], 'email' => $in['email'], 'role' => $in['role'], 'all_sites' => $r->boolean('all_sites'), 'is_active' => $r->boolean('is_active'), 'department_id' => $in['department_id'] ?? null] + $access);
        if (! empty($in['password'])) {
            $user->password = $in['password'];
        }
        $user->save();
        \App\Services\DefaultAdmin::isSystem($user) && \App\Services\DefaultAdmin::ensure();   // sign-in rights of the System Admin cannot be switched off
        \App\Services\Access\AccessEngine::flush();
        $user->sites()->sync($r->boolean('all_sites') ? [] : ($in['sites'] ?? []));
        Audit::record('user.updated', 'user', $user->email, $before, $user->only(['role', 'all_sites', 'is_active', 'bo_access', 'pos_access']));

        return redirect()->route('users.index')->with('ok', 'Saved.');
    }

    /**
     * Where the person may sign in: the Back Office, the tills, or both. Anyone who signs in at a till needs a PIN (kept as a hash, shown nowhere);
     * leaving the PIN box empty on an edit keeps the PIN they have.
     *
     * @return array<string, mixed>
     */
    private function access(Request $r, array $in, ?User $u): array
    {
        $kind = $r->input('access', 'bo');
        $bo = in_array($kind, ['bo', 'both'], true);
        $pos = in_array($kind, ['pos', 'both'], true);
        $out = ['bo_access' => $bo, 'pos_access' => $pos, 'username' => ($in['username'] ?? '') !== '' ? $in['username'] : null];
        if (! $pos) {
            return $out + ['pos_pin_hash' => null, 'pos_pin_lookup' => null, 'pos_role_template_id' => null, 'pos_login' => false];
        }
        $pin = trim((string) $r->input('pos_pin', ''));
        if ($pin === '' && ! $u?->pos_pin_hash && ! $u?->pos_login) {
            throw \Illuminate\Validation\ValidationException::withMessages(['pos_pin' => 'Give this person a POS PIN: they sign in at the till with it.']);
        }
        if ($pin !== '') {
            try {
                $out += \App\Services\PosPin::make($pin, $u?->id);
            } catch (\App\Support\ApiError $e) {
                throw \Illuminate\Validation\ValidationException::withMessages(['pos_pin' => $e->getMessage()]);
            }
        }
        $out['pos_role_template_id'] = $r->filled('pos_role_template_id') ? (int) $r->input('pos_role_template_id') : null;

        return $out;
    }

    /** Designation codes a person can be given as their main role (active ones, plus the one they already have). @return list<string> */
    public static function roleCodes(?string $current = null): array
    {
        return \App\Models\Designation::where('is_active', true)->orWhere('code', $current)->orderBy('name')->pluck('code')->all() ?: array_keys(config('backoffice.roles'));
    }

    /** Giving someone a role is giving them everything it holds: you cannot hand out more than you have, or change your own role. */
    private function guardRole(Request $r, string $role, ?User $target): void
    {
        $by = $r->user();
        if ($target && $target->role === $role) {
            return;
        }
        if ($target && $target->id === $by->id) {
            throw \Illuminate\Validation\ValidationException::withMessages(['role' => 'You cannot change your own role. Ask another administrator.']);
        }
        if ($by->isOwner()) {
            return;
        }
        $d = \App\Models\Designation::with('grants')->where('code', $role)->first();
        $codes = $d ? ($d->is_protected ? array_keys(config('backoffice.permissions')) : $d->grants->where('effect', 'allow')->pluck('permission')->all()) : (array) config("backoffice.roles.{$role}", []);
        foreach ($codes as $c) {
            if (! $by->allows($c)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['role' => "You cannot give the \"{$role}\" role because it includes \"{$c}\", which you do not hold yourself."]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function rules(?User $u): array
    {
        return ['name' => ['required', 'string', 'max:100'], 'email' => ['required', 'email', Rule::notIn([\App\Services\SupportAccess::EMAIL]), Rule::unique('users', 'email')->ignore($u?->id)],
            'username' => ['nullable', 'string', 'regex:/^[A-Za-z0-9._-]{3,40}$/', Rule::unique('users', 'username')->ignore($u?->id)], 'access' => ['nullable', 'in:bo,pos,both'],
            'pos_pin' => ['nullable', 'digits_between:4,8'], 'pos_role_template_id' => ['nullable', 'integer', 'exists:pos_role_templates,id'], 'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'role' => ['required', Rule::in(array_diff(self::roleCodes($u?->role), ['support']))], 'sites' => ['array'], 'sites.*' => ['integer', 'exists:sites,id']];
    }
}
