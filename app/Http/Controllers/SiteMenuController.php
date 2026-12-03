<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\SiteMenuService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** One site's menu: which items it sells and any price of its own. */
class SiteMenuController extends Controller
{
    public function __construct(private readonly SiteMenuService $menu) {}

    public function show(Request $r)
    {
        $sites = Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get();
        $site = $sites->firstWhere('id', (int) $r->query('site')) ?? $sites->first();

        return view('catalog.site-menu', ['sites' => $sites, 'site' => $site, 'grid' => $site ? $this->menu->grid($site) : null, 'canEdit' => $r->user()->allows('config.edit')]);
    }

    public function save(Request $r)
    {
        $site = Site::visibleTo($r->user())->findOrFail((int) $r->input('site'));
        $in = [];
        foreach ((array) $r->input('codes', []) as $code) {   // unticked boxes are absent from the request, so the list of rows shown drives it
            $in[$code] = ['available' => isset($r->input('available', [])[$code]), 'price' => (string) ($r->input('price', [])[$code] ?? '')];
        }
        try {
            $n = $this->menu->save($r->user(), $site, $in);
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('sitemenu.show', ['site' => $site->id])->with('ok', "Saved for {$site->name}: {$n['off']} switched off, {$n['back_on']} switched back on, {$n['prices']} price change(s). They reach the POS once a package is published.");
    }
}
