<?php

namespace App\Http\Controllers;

use App\Models\ConfigEntry;
use App\Models\Site;
use App\Services\ConfigService;
use App\Support\ApiError;
use Illuminate\Http\Request;

/** One generic screen for every Sale Manager entity, driven by config/entities.php. */
class ConfigController extends Controller
{
    public function __construct(private readonly ConfigService $config) {}

    public function index(Request $r, string $entity)
    {
        $def = ConfigService::def($entity);
        $rows = ConfigEntry::where('entity', $entity)->orderByDesc('is_active')->orderBy('code')->get();
        if ($entity === 'category') {   // in tree order, with the full path as the name
            $order = array_flip(array_keys($def['fields']['parent']['options']));
            $rows = $rows->sortBy(fn ($e) => ($e->is_active ? 0 : 1).'|'.str_pad((string) ($order[$e->code] ?? 99999), 6, '0', STR_PAD_LEFT))->values();
        }
        $mine = $r->user()->siteIds();
        if ($mine !== null) {   // a site-limited user sees global rows (read only) and rows within their sites
            $rows = $rows->filter(fn ($e) => empty($e->site_ids) || ! array_diff($e->site_ids, $mine))->values();
        }

        $nodes = null;
        if (in_array($entity, ['category', 'item'], true)) {   // categories nest; items are listed under every category they belong to
            $cats = $rows->where('entity', 'category')->isNotEmpty() ? $rows : ConfigEntry::where('entity', 'category')->orderByDesc('is_active')->orderBy('code')->get();
            $cats = $entity === 'category' ? $rows : $cats;
            $idOf = $cats->mapWithKeys(fn ($c) => [strtoupper((string) $c->code) => (int) $c->id]);   // TreeRows works on numeric ids; categories are referred to by code
            $groups = $cats->map(fn ($c) => (object) ['id' => (int) $c->id, 'parent_id' => $idOf[strtoupper((string) ($c->data['parent'] ?? ''))] ?? null, 'name' => $c->name, 'code' => $c->code, 'entry' => $c])
                ->sortBy(fn ($g) => str_pad((string) ($g->entry->data['position'] ?? 0), 6, '0', STR_PAD_LEFT).'|'.mb_strtolower($g->name))->values();
            $leaves = [];
            $rowsForLeaves = $entity === 'item' ? $rows : ConfigEntry::where('entity', 'item')->get();
            foreach ($rowsForLeaves as $it) {
                $cs = collect((array) ($it->data['categories'] ?? []))->map(fn ($c) => $idOf[strtoupper((string) $c)] ?? 0)->unique()->values()->all();
                $cs = $cs ?: [0];
                foreach ($cs as $c) {
                    $leaves[$c][] = ['e' => $it];
                }
            }
            $nodes = \App\Support\TreeRows::build($groups, $entity === 'item' ? $leaves : array_map(fn ($l) => array_fill(0, count($l), []), $leaves), [], 'No category');
        }

        return view('config.index', ['nodes' => $nodes, 'entity' => $entity, 'def' => $def, 'rows' => $rows, 'sites' => Site::orderBy('name')->get()->keyBy('id'), 'svc' => $this->config]);
    }

    /** Switch the weekly automatic Best sellers / Top earners tabs on or off, or build them now. */
    public function quickMenuAuto(Request $r)
    {
        if ($r->input('do') === 'now') {
            $n = app(\App\Services\QuickMenuAuto::class)->run();

            return back()->with('ok', $n ? "Wrote $n automatic tab(s) as drafts. Publish them to reach the tills." : 'There are no sales in the last month to build from yet.');
        }
        \App\Services\QuickMenuAuto::setEnabled($r->boolean('enabled'));

        return back()->with('ok', $r->boolean('enabled') ? 'Automatic quick menus are on: every Monday the tabs are rebuilt as drafts.' : 'Automatic quick menus are off.');
    }

    public function create(string $entity)
    {
        return view('config.form', ['entity' => $entity, 'def' => ConfigService::def($entity), 'row' => null, 'sites' => $this->sites()]);
    }

    public function store(Request $r, string $entity)
    {
        try {
            $this->config->save($r->user(), $entity, null, $r->all());
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('config.index', $entity)->with('ok', 'Saved. It reaches the POS once a package containing it is published.');
    }

    public function edit(Request $r, string $entity, ConfigEntry $entry)
    {
        abort_unless($entry->entity === $entity, 404);

        return view('config.form', ['entity' => $entity, 'def' => ConfigService::def($entity, $entry), 'row' => $entry, 'sites' => $this->sites(), 'canEdit' => $this->config->canTouch($r->user(), $entry)]);
    }

    public function update(Request $r, string $entity, ConfigEntry $entry)
    {
        abort_unless($entry->entity === $entity, 404);
        try {
            $this->config->save($r->user(), $entity, $entry, $r->all(), (int) $r->input('revision'));
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('config.index', $entity)->with('ok', 'Saved.');
    }

    public function toggle(Request $r, string $entity, ConfigEntry $entry)
    {
        abort_unless($entry->entity === $entity, 404);
        try {
            $e = $this->config->toggle($r->user(), $entry, $r->input('reason'));
        } catch (ApiError $ex) {
            return back()->withErrors(['form' => $ex->getMessage()]);
        }

        return back()->with('ok', $e->is_active ? 'Switched on.' : 'Retired. Past sales keep their record.');
    }

    /** A menu picture, for the previews on the forms. */
    public function image(string $sha)
    {
        $img = \App\Models\MenuImage::find($sha) ?? abort(404);

        return response(base64_decode($img->data), 200, ['Content-Type' => $img->mime, 'Cache-Control' => 'private, max-age=86400', 'ETag' => '"'.$img->sha1.'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function sites()
    {
        return Site::where('is_active', true)->orderBy('name')->get();
    }
}
