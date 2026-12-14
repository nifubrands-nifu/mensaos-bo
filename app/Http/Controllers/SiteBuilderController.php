<?php

namespace App\Http\Controllers;

use App\Models\Website;
use App\Services\Audit;
use App\Services\GuestBrandService;
use App\Services\SiteTemplates;
use Illuminate\Http\Request;

/** The website builder: pick a template, add and arrange blocks on the home page and on the venue's own pages, see it live, save. */
class SiteBuilderController extends Controller
{
    public function __construct(private readonly PublicSiteController $site) {}

    /** The venue's own pictures that a block may use. @return array{list<array>, list<string>} */
    private function pictures(Website $w): array
    {
        $pics = GuestBrandService::images('website', $w->id);
        $all = collect([$pics['cover'], $pics['logo']])->filter()->merge($pics['gallery'])->unique('sha1')->values();
        $list = $all->map(fn ($i) => ['sha' => $i->sha1, 'role' => $i->role, 'caption' => (string) $i->caption, 'url' => route('web.brandimg', [$w->slug, $i->sha1])])->all();

        return [$list, $all->pluck('sha1')->all()];
    }

    public function show(Request $r, Website $website)
    {
        [$images] = $this->pictures($website);
        $starters = [];
        foreach (array_keys(SiteTemplates::ALL) as $k) {
            $starters[$k] = SiteTemplates::starter($k, $website);
        }
        $data = ['tpl' => SiteTemplates::template($website), 'home' => SiteTemplates::homeBlocks($website), 'pages' => SiteTemplates::customPages($website), 'images' => $images, 'defs' => SiteTemplates::blockDefs(),
            'templates' => SiteTemplates::ALL, 'starters' => $starters, 'backgrounds' => SiteTemplates::BACKGROUNDS, 'max' => ['pages' => SiteTemplates::MAX_PAGES, 'blocks' => SiteTemplates::MAX_BLOCKS],
            'urls' => ['save' => route('online.builder.save', $website), 'preview' => route('online.builder.preview', $website), 'design' => route('online.edit', [$website, 'tab' => 'design']), 'site' => route('site.home', $website->slug)],
            'canEdit' => $r->user()->allows('config.edit'), 'live' => SiteTemplates::features($website)['site'] && $website->is_active];

        return view('online.builder', ['w' => $website, 'data' => $data]);
    }

    /** Read the editor's draft: tidy it and refuse anything that is not a layout. @return array{0: array, 1: string} */
    private function draft(Request $r, Website $website): array
    {
        [, $shas] = $this->pictures($website);
        $raw = $r->input('layout');
        $in = is_string($raw) ? json_decode($raw, true) : $raw;
        abort_unless(is_array($in), 422, 'The page could not be read.');
        $tpl = (string) $r->input('template', '');

        return [SiteTemplates::cleanLayout($in, $shas), array_key_exists($tpl, SiteTemplates::ALL) ? $tpl : SiteTemplates::template($website)];
    }

    public function save(Request $r, Website $website)
    {
        abort_if(strlen((string) $r->getContent()) > 600000, 413);
        [$layout, $tpl] = $this->draft($r, $website);
        $sp = $website->site_pages ?? [];
        $sp['layout'] = $layout;
        $website->update(['site_pages' => $sp, 'template' => $tpl]);
        Audit::record('website.builder', 'website', $website->slug, null, ['template' => $tpl, 'home' => count($layout['home']), 'pages' => count($layout['pages'])], null, $website->site_id);

        return response()->json(['ok' => true, 'layout' => $layout]);
    }

    public function preview(Request $r, Website $website)
    {
        [$layout, $tpl] = $this->draft($r, $website);
        $which = (string) $r->input('which', 'home');
        if ($which !== 'home' && ! collect($layout['pages'])->contains('slug', $which)) {
            $which = 'home';
        }

        return response()->json(['html' => $this->site->draft($website, $layout, $tpl, $which)]);
    }
}
