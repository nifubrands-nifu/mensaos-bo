<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Department;
use App\Models\JobTitle;
use App\Models\Site;
use App\Models\Sop;
use App\Models\SopVersion;
use App\Services\SopService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The SOP library: write, version, publish, and see who has read the current version. */
class SopController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly SopService $svc) {}

    public function index(Request $r)
    {
        $u = $r->user();
        $sops = Sop::orderBy('title')->get();
        $stats = $sops->mapWithKeys(fn (Sop $s) => [$s->id => $s->current_version_id ? $this->svc->progress($u, $s) : null]);
        $versions = SopVersion::whereIn('id', $sops->pluck('current_version_id')->filter())->get()->keyBy('id');
        $drafts = SopVersion::where('status', 'draft')->pluck('number', 'sop_id');
        $rules = DB::table('sop_assignments')->select('sop_id')->distinct()->pluck('sop_id')->flip();

        return view('sops.index', ['sops' => $sops, 'stats' => $stats, 'versions' => $versions, 'drafts' => $drafts, 'rules' => $rules, 'depts' => Department::pluck('name', 'id')]);
    }

    public function edit(Request $r, ?Sop $sop = null)
    {
        $draft = $sop ? SopVersion::where('sop_id', $sop->id)->where('status', 'draft')->first() : null;
        $current = $sop?->current_version_id ? SopVersion::find($sop->current_version_id) : null;
        $rules = $sop ? DB::table('sop_assignments')->where('sop_id', $sop->id)->get() : collect();

        return view('sops.edit', ['sop' => $sop, 'draft' => $draft, 'current' => $current, 'depts' => Department::orderBy('name')->get(), 'titles' => JobTitle::orderBy('name')->get(), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(),
            'selTitles' => $rules->pluck('job_title_id')->filter()->unique()->values()->all(), 'selSites' => $rules->pluck('site_id')->filter()->unique()->values()->all(), 'mustRead' => $rules->isNotEmpty(),
            'history' => $sop ? SopVersion::where('sop_id', $sop->id)->orderByDesc('number')->get() : collect()]);
    }

    public function show(Request $r, Sop $sop)
    {
        $v = $sop->current_version_id ? SopVersion::find($sop->current_version_id) : null;

        return view('sops.show', ['sop' => $sop, 'v' => $v, 'p' => $v ? $this->svc->progress($r->user(), $sop) : null, 'history' => SopVersion::where('sop_id', $sop->id)->orderByDesc('number')->get()]);
    }

    public function save(Request $r)
    {
        return $this->guard(function () use ($r) {
            $sop = $this->svc->save($r->user(), $r->filled('id') ? Sop::findOrFail($r->input('id')) : null, $r->all());
            if ($r->filled('body')) {
                $this->svc->saveDraft($r->user(), $sop, (string) $r->input('body'), $r->input('change_note'));
                if ($r->input('action') === 'publish') {
                    $v = $this->svc->publish($r->user(), $sop);

                    return redirect()->route('sops.show', $sop)->with('ok', "Version {$v->number} is published. Staff who must read it have been told.");
                }
            } elseif ($r->input('action') === 'publish') {
                $v = $this->svc->publish($r->user(), $sop);

                return redirect()->route('sops.show', $sop)->with('ok', "Version {$v->number} is published.");
            }

            return redirect()->route('sops.edit', $sop)->with('ok', 'Saved.');
        });
    }

    public function toggle(Request $r, Sop $sop)
    {
        return $this->guard(function () use ($r, $sop) {
            $this->svc->setActive($r->user(), $sop, ! $sop->is_active);

            return back()->with('ok', $sop->is_active ? 'Switched on.' : 'Switched off; staff no longer see it.');
        });
    }
}
