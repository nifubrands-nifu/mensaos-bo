<?php

namespace App\Http\Controllers;

use App\Models\AccessReview;
use App\Models\AccessReviewItem;
use App\Models\AuditEntry;
use App\Models\Designation;
use App\Models\Site;
use App\Models\User;
use App\Models\UserDesignation;
use App\Models\UserPermission;
use App\Services\Access\AccessAdmin;
use App\Services\Access\AccessCatalogue;
use App\Services\Access\AccessEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Administration > Access control: designations, people, compare, simulate, audit, reviews, policies. */
class AccessController extends Controller
{
    private function real(): \Illuminate\Database\Eloquent\Builder
    {
        return User::where('email', '!=', \App\Services\SupportAccess::EMAIL);
    }

    // ------------------------------------------------------------ designations

    public function index()
    {
        $ds = Designation::withCount('grants')->orderByDesc('is_protected')->orderBy('name')->get();
        $main = User::selectRaw('role, count(*) n')->groupBy('role')->pluck('n', 'role');
        $extra = UserDesignation::selectRaw('designation_id, count(*) n')->groupBy('designation_id')->pluck('n', 'designation_id');

        return view('access.index', ['designations' => $ds, 'main' => $main, 'extra' => $extra, 'pending' => UserPermission::where('status', 'pending')->count()]);
    }

    public function create()
    {
        return view('access.designation', ['d' => null, 'grants' => [], 'groups' => AccessCatalogue::grouped(), 'all' => Designation::orderBy('name')->get()]);
    }

    public function store(Request $r)
    {
        $in = $r->validate(['name' => ['required', 'string', 'max:80'], 'code' => ['nullable', 'string', 'max:40'], 'description' => ['nullable', 'string', 'max:255'], 'copy_from' => ['nullable', 'integer', 'exists:designations,id']]);
        $d = AccessAdmin::createDesignation($r->user(), $in['name'], $in['code'] ?? null, $in['description'] ?? null, $in['copy_from'] ?? null);

        return redirect()->route('access.designation', $d)->with('ok', 'Designation created. Choose what it can do.');
    }

    public function edit(Designation $d)
    {
        return view('access.designation', ['d' => $d, 'grants' => AccessAdmin::grantsOf($d), 'groups' => AccessCatalogue::grouped(), 'all' => collect(),
            'people' => User::where('role', $d->code)->orderBy('name')->get(), 'extraPeople' => UserDesignation::where('designation_id', $d->id)->with('user')->get()]);
    }

    /** Step 1 shows what the change would do; step 2 (confirmed) saves it. */
    public function update(Request $r, Designation $d)
    {
        $in = $r->validate(['name' => ['required', 'string', 'max:80'], 'description' => ['nullable', 'string', 'max:255'], 'version' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:255']]);
        $grants = AccessAdmin::parseGrants((array) $r->input('perm', []), (array) $r->input('days', []), (array) $r->input('from', []), (array) $r->input('to', []));
        if (! $r->boolean('confirmed')) {
            abort_if($d->is_protected, 403, 'The owner designation cannot be edited.');

            return view('access.impact', ['d' => $d, 'in' => $in, 'grants' => $grants, 'impact' => AccessAdmin::impact($d, $grants, $r->user()), 'post' => $r->only(['name', 'description', 'version', 'perm', 'days', 'from', 'to'])]);
        }
        AccessAdmin::saveDesignation($r->user(), $d, $in['name'], $in['description'] ?? null, $grants, (int) $in['version'], (string) ($in['reason'] ?? ''));

        return redirect()->route('access.designation', $d)->with('ok', 'Saved. The change applies straight away.');
    }

    public function toggle(Request $r, Designation $d)
    {
        AccessAdmin::setActive($r->user(), $d, ! $d->is_active, (string) $r->input('reason'));

        return back()->with('ok', $d->fresh()->is_active ? 'Designation switched on.' : 'Designation switched off.');
    }

    public function reset(Request $r, Designation $d)
    {
        AccessAdmin::resetToTemplate($r->user(), $d, (string) $r->input('reason'));

        return back()->with('ok', 'Back to the built-in template.');
    }

    public function destroy(Request $r, Designation $d)
    {
        AccessAdmin::delete($r->user(), $d, (string) $r->input('reason'));

        return redirect()->route('access.index')->with('ok', 'Designation deleted.');
    }

    public function catalogue()
    {
        $holders = [];
        foreach (Designation::with('grants')->get() as $d) {
            foreach ($d->is_protected ? array_keys(AccessCatalogue::codes()) : $d->grants->where('effect', 'allow')->pluck('permission')->all() as $p) {
                $holders[$p][] = $d->name;
            }
        }

        return view('access.catalogue', ['groups' => AccessCatalogue::grouped(), 'holders' => $holders, 'pos' => (array) config('backoffice.pos_permissions')]);
    }

    // ------------------------------------------------------------ the rights grid (designations across, rights down, like the till's grid)

    public function grid()
    {
        $ds = Designation::where('is_active', true)->orderByDesc('is_protected')->orderBy('name')->get();
        $cells = [];
        $cond = [];
        foreach ($ds as $d) {
            $g = $d->is_protected ? [] : AccessAdmin::grantsOf($d);
            foreach (AccessCatalogue::codes() as $code => $label) {
                $cells[$d->id][$code] = $d->is_protected ? 'allow' : ($g[$code]['effect'] ?? 'default');
                ! empty($g[$code]['conditions']) && $cond[$d->id][$code] = AccessEngine::describe($g[$code]['conditions']);
            }
        }

        return view('access.grid', ['ds' => $ds, 'cells' => $cells, 'cond' => $cond, 'groups' => AccessCatalogue::grouped(), 'codes' => AccessCatalogue::codes(), 'can' => auth()->user()->allows('access.manage')]);
    }

    /** What the staged clicks come to, per designation: new grants, built from today's grants so conditions on untouched cells survive. */
    private function staged(Request $r): array
    {
        $out = [];
        foreach ((array) $r->input('changes', []) as $did => $cs) {
            $d = Designation::find((int) $did);
            if (! $d || $d->is_protected || ! $d->is_active) {
                continue;
            }
            $g = AccessAdmin::grantsOf($d);
            $n = 0;
            foreach ((array) $cs as $code => $status) {
                if (! AccessCatalogue::exists((string) $code) || ! in_array($status, ['allow', 'deny', 'default'], true)) {
                    continue;
                }
                $cur = $g[$code]['effect'] ?? 'default';
                if ($cur === $status) {
                    continue;
                }
                $status === 'default' ? $g = array_diff_key($g, [$code => 1]) : $g[$code] = ['effect' => $status, 'conditions' => null];
                $n++;
            }
            $n && $out[$d->id] = ['d' => $d, 'grants' => $g, 'version' => $d->version, 'n' => $n];
        }

        return $out;
    }

    public function gridReview(Request $r)
    {
        $staged = $this->staged($r);
        if (! $staged) {
            return redirect()->route('access.grid')->with('ok', 'Nothing changed.');
        }
        $rows = collect($staged)->map(fn ($x) => $x + ['impact' => AccessAdmin::impact($x['d'], $x['grants'], $r->user())])->all();

        return view('access.grid_review', ['rows' => $rows, 'codes' => AccessCatalogue::codes(), 'changes' => (array) $r->input('changes', [])]);
    }

    public function gridSave(Request $r)
    {
        $r->validate(['reason' => ['required', 'string', 'max:255']]);
        $staged = $this->staged($r);
        $versions = (array) $r->input('versions', []);
        \Illuminate\Support\Facades\DB::transaction(function () use ($r, $staged, $versions) {
            foreach ($staged as $id => $x) {
                AccessAdmin::saveDesignation($r->user(), $x['d'], $x['d']->name, $x['d']->description, $x['grants'], (int) ($versions[$id] ?? $x['version']), (string) $r->input('reason'));
            }
        });

        return redirect()->route('access.grid')->with('ok', 'Saved for '.count($staged).' '.\Illuminate\Support\Str::plural('designation', count($staged)).'. The change applies straight away.');
    }

    public function people()
    {
        $users = $this->real()->orderBy('name')->get();
        $designations = Designation::pluck('name', 'code');
        $extra = UserDesignation::selectRaw('user_id, count(*) n')->groupBy('user_id')->pluck('n', 'user_id');
        $over = UserPermission::selectRaw('user_id, count(*) n')->groupBy('user_id')->pluck('n', 'user_id');

        return view('access.people', compact('users', 'designations', 'extra', 'over'));
    }

    // ------------------------------------------------------------ people

    public function user(User $user)
    {
        abort_if($user->email === \App\Services\SupportAccess::EMAIL, 404);
        $rows = [];
        foreach (AccessCatalogue::codes() as $code => $label) {
            $rows[$code] = AccessEngine::evaluate($user, $code);
        }

        return view('access.user', ['u' => $user, 'rows' => $rows, 'groups' => AccessCatalogue::grouped(), 'designations' => Designation::where('is_active', true)->where('is_protected', false)->orderBy('name')->get(),
            'extras' => UserDesignation::with('designation')->where('user_id', $user->id)->get(), 'overrides' => UserPermission::where('user_id', $user->id)->get()->keyBy('permission'),
            'sites' => Site::orderBy('name')->get(), 'maxDays' => AccessEngine::policies()['max_override_days'], 'history' => AuditEntry::where('action', 'like', 'perm.%')->where('entity_type', 'user')->where('entity_id', $user->email)->latest('id')->limit(15)->get()]);
    }

    public function userDesignations(Request $r, User $user)
    {
        $rows = [];
        foreach ((array) $r->input('extra', []) as $row) {
            if (empty($row['designation_id'])) {
                continue;
            }
            $rows[] = ['designation_id' => (int) $row['designation_id'], 'valid_from' => $row['valid_from'] ?? null, 'valid_to' => $row['valid_to'] ?? null, 'site_ids' => array_filter((array) ($row['site_ids'] ?? []))];
        }
        AccessAdmin::setUserDesignations($r->user(), $user, $rows, (string) $r->input('reason'));

        return back()->with('ok', 'Extra designations saved.');
    }

    public function userOverrides(Request $r, User $user)
    {
        $reason = (string) $r->input('reason');
        $n = 0;
        $wait = 0;
        foreach ((array) $r->input('ov', []) as $code => $effect) {
            $cur = UserPermission::where('user_id', $user->id)->where('permission', $code)->first();
            $effect = $effect === 'inherit' ? '' : $effect;
            if (($cur?->effect ?? '') === $effect && ($effect === '' || $cur->status !== 'rejected')) {
                continue; // unchanged
            }
            $row = AccessAdmin::setOverride($r->user(), $user, (string) $code, $effect, $reason, $r->input("expires.$code") ?: $r->input('expires'), array_filter((array) $r->input('sites', [])) ?: null);
            $n++;
            $wait += $row && $row->status === 'pending' ? 1 : 0;
        }

        return back()->with('ok', $n === 0 ? 'Nothing changed.' : "{$n} change(s) saved".($wait ? ", {$wait} waiting for a second person to approve." : '.'));
    }

    public function decide(Request $r, UserPermission $override)
    {
        AccessAdmin::decide($r->user(), $override, $r->input('decision') === 'approve', (string) $r->input('reason'));

        return back()->with('ok', 'Decision recorded.');
    }

    // ------------------------------------------------------------ compare / copy

    /** @return array{0: string, 1: Designation|User} */
    private function subject(?string $ref): ?array
    {
        if (! $ref || ! str_contains($ref, ':')) {
            return null;
        }
        [$k, $id] = explode(':', $ref, 2);
        $m = $k === 'd' ? Designation::find((int) $id) : ($k === 'u' ? $this->real()->find((int) $id) : null);

        return $m ? [$k, $m] : null;
    }

    public function compare(Request $r)
    {
        $a = $this->subject($r->query('a'));
        $b = $this->subject($r->query('b'));
        $result = null;
        $kind = null;
        if ($a && $b && $a[0] === $b[0]) {
            $kind = $a[0];
            if ($kind === 'd') {
                $result = AccessAdmin::compareDesignations($a[1], $b[1]);
            } else {
                $rows = [];
                foreach (AccessCatalogue::codes() as $c => $label) {
                    $x = AccessEngine::evaluate($a[1], $c);
                    $y = AccessEngine::evaluate($b[1], $c);
                    $rows[] = ['code' => $c, 'label' => $label, 'a' => $x['allowed'] ? 'allow' : '—', 'b' => $y['allowed'] ? 'allow' : '—', 'same' => $x['allowed'] === $y['allowed']];
                }
                $result = ['rows' => $rows, 'differences' => count(array_filter($rows, fn ($x) => ! $x['same']))];
            }
        }

        return view('access.compare', ['designations' => Designation::orderBy('name')->get(), 'users' => $this->real()->orderBy('name')->get(), 'a' => $a, 'b' => $b, 'result' => $result, 'kind' => $kind, 'mismatch' => $a && $b && $a[0] !== $b[0]]);
    }

    public function copy(Request $r)
    {
        $a = $this->subject($r->input('a'));
        $b = $this->subject($r->input('b'));
        abort_unless($a && $b && $a[0] === $b[0], 422, 'Choose two designations or two people.');
        if ($a[0] === 'd') {
            AccessAdmin::copyDesignation($r->user(), $a[1], $b[1], $r->input('mode') === 'merge' ? 'merge' : 'replace', (string) $r->input('reason'));
        } else {
            AccessAdmin::copyUserAccess($r->user(), $a[1], $b[1], (string) $r->input('reason'));
        }

        return redirect()->route('access.compare', ['a' => $r->input('a'), 'b' => $r->input('b')])->with('ok', 'Copied. Both sides are shown again below.');
    }

    // ------------------------------------------------------------ simulate

    public function simulate(Request $r)
    {
        $u = $r->filled('user') ? $this->real()->find((int) $r->query('user')) : null;
        $site = $r->filled('site') ? (int) $r->query('site') : null;
        $at = $r->filled('at') ? Carbon::parse($r->query('at')) : now();
        $rows = [];
        $one = null;
        if ($u) {
            foreach (AccessCatalogue::codes() as $code => $label) {
                $rows[$code] = AccessEngine::evaluate($u, $code, $site, $at);
            }
            if ($r->filled('permission') && AccessCatalogue::exists((string) $r->query('permission'))) {
                $one = ['code' => (string) $r->query('permission')] + $rows[(string) $r->query('permission')];
            }
        }

        return view('access.simulate', ['users' => $this->real()->orderBy('name')->get(), 'sites' => Site::orderBy('name')->get(), 'u' => $u, 'site' => $site, 'at' => $at, 'rows' => $rows, 'one' => $one, 'codes' => AccessCatalogue::codes()]);
    }

    // ------------------------------------------------------------ audit

    public function audit(Request $r)
    {
        $q = AuditEntry::with('actor')->where('action', 'like', 'perm.%')->latest('id');
        if ($r->filled('action')) {
            $q->where('action', $r->query('action'));
        }
        if ($r->filled('who')) {
            $q->where('entity_id', 'like', '%'.$r->query('who').'%');
        }

        return view('access.audit', ['entries' => $q->paginate(50)->withQueryString(), 'actions' => AuditEntry::where('action', 'like', 'perm.%')->distinct()->orderBy('action')->pluck('action')]);
    }

    // ------------------------------------------------------------ reviews

    public function reviews()
    {
        return view('access.reviews', ['reviews' => AccessReview::withCount(['items', 'items as pending_count' => fn ($q) => $q->where('decision', 'pending')])->latest('id')->get()]);
    }

    public function startReview(Request $r)
    {
        $rev = AccessAdmin::startReview($r->user(), (string) $r->input('name'));

        return redirect()->route('access.review', $rev)->with('ok', 'Review started: decide keep or revoke for each person.');
    }

    public function review(AccessReview $review)
    {
        return view('access.review', ['r' => $review, 'items' => $review->items()->with('user')->get()]);
    }

    public function decideItem(Request $r, AccessReviewItem $item)
    {
        if ($r->input('decision') === 'revoke') {
            AccessAdmin::revokeItem($r->user(), $item, $r->input('note'));
        } else {
            AccessAdmin::decideItem($r->user(), $item, 'keep', $r->input('note'));
        }

        return back()->with('ok', 'Recorded.');
    }

    public function closeReview(Request $r, AccessReview $review)
    {
        AccessAdmin::closeReview($r->user(), $review);

        return back()->with('ok', 'Review closed.');
    }

    // ------------------------------------------------------------ policies

    public function policies()
    {
        return view('access.policies', ['p' => AccessEngine::policies(), 'groups' => AccessCatalogue::grouped()]);
    }

    public function savePolicies(Request $r)
    {
        AccessAdmin::savePolicies($r->user(), (array) $r->input('deny', []), (array) $r->input('owner_only', []), (int) $r->input('max_override_days', 90), $r->boolean('critical_approval'), (string) $r->input('reason'));

        return back()->with('ok', 'Policies saved.');
    }
}
