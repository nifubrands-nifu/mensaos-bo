<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\PosRoleTemplate;
use App\Models\User;
use App\Services\HrService;
use App\Services\PosPermissions;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Till permissions: the role grid, copy/insert between roles, and each person's own settings. */
class PosPermissionController extends Controller
{
    public function __construct(private readonly HrService $hr) {}

    private function guard(callable $fn)
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }
    }

    private function json(callable $fn): JsonResponse
    {
        try {
            return response()->json(['ok' => true] + (array) $fn());
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'error' => collect($e->errors())->flatten()->first()], 422);
        } catch (ApiError $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], $e->status);
        }
    }

    public function index(Request $r)
    {
        PosPermissions::ensureOwner();
        $roles = PosRoleTemplate::where('is_active', true)->orderByDesc('is_system')->orderBy('name')->get();

        return view('hr.permissions', ['roles' => $roles, 'cells' => $roles->mapWithKeys(fn ($t) => [$t->id => PosPermissions::roleCells($t)])->all(), 'groups' => PosPermissions::grouped(),
            'catalog' => PosPermissions::catalog(), 'can' => PosPermissions::canManage($r->user())]);
    }

    public function cell(Request $r): JsonResponse
    {
        $in = $r->validate(['role' => ['required', 'integer', 'exists:pos_role_templates,id'], 'code' => ['required', 'string', 'max:40'], 'status' => ['required', 'string', 'max:8']]);

        return $this->json(function () use ($r, $in) {
            $t = PosPermissions::setRoleCell($r->user(), PosRoleTemplate::findOrFail($in['role']), $in['code'], $in['status']);

            return ['status' => PosPermissions::roleCells($t)[$in['code']] ?? PosPermissions::DEFAULT, 'count' => count(PosPermissions::roleGrants($t))];
        });
    }

    public function group(Request $r): JsonResponse
    {
        $in = $r->validate(['role' => ['required', 'integer', 'exists:pos_role_templates,id'], 'group' => ['required', 'string', 'max:60'], 'status' => ['required', 'string', 'max:8']]);

        return $this->json(function () use ($r, $in) {
            $t = PosPermissions::setRoleGroup($r->user(), PosRoleTemplate::findOrFail($in['role']), $in['group'], $in['status']);

            return ['cells' => PosPermissions::roleCells($t), 'count' => count(PosPermissions::roleGrants($t))];
        });
    }

    // ---------------------------------------------------------------- the till's advanced menu, per designation

    public function menu(Request $r)
    {
        $titles = \App\Models\JobTitle::where('is_active', true)->orderBy('name')->get();

        // the till rights each designation's role holds: a button in the menu still stays off the till if its right is missing
        $tpls = PosRoleTemplate::all()->keyBy('id');
        $held = $titles->mapWithKeys(fn ($t) => [$t->id => PosPermissions::roleGrants($t->pos_role_template_id ? ($tpls[$t->pos_role_template_id] ?? null) : null)])->all();

        return view('hr.permissions_menu', ['held' => $held, 'needs' => \App\Services\BaseDesignations::MENU_NEEDS, 'titles' => $titles, 'sections' => \App\Services\BaseDesignations::MENU_SECTIONS, 'homes' => \App\Services\BaseDesignations::HOMES, 'can' => $r->user()->allows('access.manage') && $r->user()->allows('hr.approve')]);
    }

    public function menuSet(Request $r): JsonResponse
    {
        $in = $r->validate(['title' => ['required', 'integer', 'exists:job_titles,id'], 'what' => ['required', 'string', 'max:60'], 'on' => ['nullable', 'boolean']]);

        return $this->json(function () use ($r, $in) {
            $res = $this->hr->setMenu($r->user(), \App\Models\JobTitle::findOrFail($in['title']), $in['what'], array_key_exists('on', $in) ? (bool) $in['on'] : null);

            return ['menu' => $res['menu'] === null ? array_keys(\App\Services\BaseDesignations::MENU) : $res['menu'], 'full' => $res['menu'] === null, 'home' => $res['home']];
        });
    }

    /** Preview of "insert permissions": what changes, and where the target says the opposite. */
    public function insertPreview(Request $r)
    {
        $in = $r->validate(['from' => ['required', 'integer', 'exists:pos_role_templates,id'], 'to' => ['required', 'integer', 'exists:pos_role_templates,id', 'different:from']]);
        $from = PosRoleTemplate::findOrFail($in['from']);
        $to = PosRoleTemplate::findOrFail($in['to']);

        return view('hr.permissions_insert', ['from' => $from, 'to' => $to, 'preview' => PosPermissions::previewInsert($from, $to), 'can' => PosPermissions::canManage($r->user())]);
    }

    public function insertApply(Request $r)
    {
        $in = $r->validate(['from' => ['required', 'integer', 'exists:pos_role_templates,id'], 'to' => ['required', 'integer', 'exists:pos_role_templates,id', 'different:from'], 'resolve' => ['nullable', 'array']]);

        return $this->guard(function () use ($r, $in) {
            $res = PosPermissions::insert($r->user(), PosRoleTemplate::findOrFail($in['from']), PosRoleTemplate::findOrFail($in['to']), array_map('strval', (array) ($in['resolve'] ?? [])));

            return redirect()->route('hr.perms')->with('ok', "Inserted: {$res['applied']} permission(s) changed".($res['kept'] ? ", {$res['kept']} conflicting one(s) kept as they were" : '').'.');
        });
    }

    // ---------------------------------------------------------------- people

    public function people(Request $r)
    {
        PosPermissions::ensureOwner();
        $count = fn (string $type) => DB::table('pos_permission_overrides')->where('subject_type', $type)->selectRaw('subject_id, count(*) n')->groupBy('subject_id')->pluck('n', 'subject_id');
        $tpl = PosRoleTemplate::all()->keyBy('id');
        $employees = Employee::whereNotIn('status', ['left'])->orderBy('first_name')->get()->filter(fn ($e) => $this->hr->canSee($r->user(), $e));
        $users = User::where('pos_access', true)->orderBy('name')->get();

        return view('hr.permissions_people', ['employees' => $employees, 'users' => $users, 'tpl' => $tpl, 'empN' => $count('employee'), 'userN' => $count('user')]);
    }

    public function person(Request $r, string $type, int $id)
    {
        abort_unless(in_array($type, ['employee', 'user'], true), 404);
        PosPermissions::ensureOwner();
        if ($type === 'employee') {
            $p = Employee::findOrFail($id);
            abort_unless($this->hr->canSee($r->user(), $p), 403);
            $t = $p->pos_role_template_id ? PosRoleTemplate::find($p->pos_role_template_id) : null;
            $name = $p->display_name;
            $owner = false;
            $everything = false;
        } else {
            $p = User::findOrFail($id);
            $t = $p->pos_role_template_id ? PosRoleTemplate::find($p->pos_role_template_id) : null;
            $name = $p->name;
            $owner = $p->role === 'owner';
            $everything = ! $t;
        }
        $roleGrants = $owner || $everything ? PosPermissions::allCodes() : PosPermissions::roleGrants($t);
        $role = $t ? PosPermissions::roleCells($t) : [];

        return view('hr.permissions_person', ['type' => $type, 'id' => $id, 'name' => $name, 'template' => $t, 'owner' => $owner, 'everything' => $everything, 'roleGrants' => array_flip($roleGrants), 'roleCells' => $role,
            'over' => PosPermissions::overrides($type, $id), 'groups' => PosPermissions::grouped(), 'catalog' => PosPermissions::catalog(), 'can' => PosPermissions::canManage($r->user()) && ! $owner,
            'effective' => array_flip(PosPermissions::effective($type, $id, $t, $owner, $everything))]);
    }

    public function personCell(Request $r, string $type, int $id): JsonResponse
    {
        $in = $r->validate(['code' => ['required', 'string', 'max:40'], 'status' => ['required', 'string', 'max:8']]);

        return $this->json(function () use ($r, $type, $id, $in) {
            PosPermissions::setPersonCell($r->user(), $type, $id, $in['code'], $in['status']);

            return ['status' => $in['status']];
        });
    }

    public function personClear(Request $r, string $type, int $id)
    {
        abort_unless(in_array($type, ['employee', 'user'], true), 404);

        return $this->guard(function () use ($r, $type, $id) {
            $n = PosPermissions::clearPerson($r->user(), $type, $id);

            return back()->with('ok', $n ? "Removed $n personal setting(s): this person now follows their role." : 'Nothing to remove.');
        });
    }
}
