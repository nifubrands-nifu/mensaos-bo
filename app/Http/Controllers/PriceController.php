<?php

namespace App\Http\Controllers;

use App\Models\ConfigEntry;
use App\Services\ConfigService;
use App\Services\PriceListService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The price grid of one price list. */
class PriceController extends Controller
{
    public function __construct(private readonly PriceListService $prices, private readonly ConfigService $config) {}

    public function show(Request $r, ConfigEntry $entry)
    {
        abort_unless($entry->entity === 'price_list', 404);
        $mine = $r->user()->siteIds();
        abort_if($mine !== null && ! empty($entry->site_ids) && ! array_intersect($entry->site_ids, $mine), 404);

        return view('prices.list', ['list' => $entry, 'text' => old('prices', $this->prices->toText($entry)), 'count' => count($this->prices->rows($entry)),
            'canEdit' => $r->user()->allows('config.edit') && $this->config->canTouch($r->user(), $entry),
            'unpriced' => $this->prices->unpriced($entry), 'rounding' => PriceListService::ROUNDING, 'preview' => session('bulk_preview'), 'bulkIn' => old('bulk', [])]);
    }

    /** Bulk change: "preview" only reports old → new; "apply" makes the change (and audits it). */
    public function bulk(Request $r, ConfigEntry $entry)
    {
        abort_unless($entry->entity === 'price_list', 404);
        abort_unless($this->config->canTouch($r->user(), $entry), 403);
        $in = (array) $r->input('bulk', []);
        $apply = $r->input('do') === 'apply';
        try {
            $res = $this->prices->bulk($r->user(), $entry, $in, $apply);
        } catch (ValidationException $e) {
            return redirect()->route('prices.show', $entry)->withInput()->withErrors(['bulk' => collect($e->errors())->flatten()->first()]);
        } catch (ApiError $e) {
            return redirect()->route('prices.show', $entry)->withInput()->withErrors(['bulk' => $e->getMessage()]);
        }
        if ($apply) {
            return redirect()->route('prices.show', $entry)->with('ok', count($res['changes']).' price(s) changed. They reach the POS once a package is published.');
        }

        return redirect()->route('prices.show', $entry)->withInput()->with('bulk_preview', $res);
    }

    /** Days × active price lists, with lists that clash at the same priority flagged. */
    public function schedule(Request $r)
    {
        $mine = $r->user()->siteIds();
        $lists = ConfigEntry::where('entity', 'price_list')->where('is_active', true)->orderByDesc('data->priority')->orderBy('name')->get()
            ->filter(fn ($l) => $mine === null || empty($l->site_ids) || array_intersect($l->site_ids, $mine))->values();
        $conflicts = PriceListService::conflicts($lists->map(fn ($l) => ['name' => $l->name, 'is_active' => true, 'data' => $l->data, 'site_ids' => $l->site_ids ?? [], 'effective_from' => optional($l->effective_from)->toDateString(), 'effective_to' => optional($l->effective_to)->toDateString()])->all());

        return view('prices.schedule', ['lists' => $lists, 'conflicts' => $conflicts]);
    }

    public function save(Request $r, ConfigEntry $entry)
    {
        abort_unless($entry->entity === 'price_list', 404);
        try {
            $n = $this->prices->save($r->user(), $entry, (string) $r->input('prices', ''));
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors(['prices' => $e->errors()['prices'] ?? ['Check the lines.']]);
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('prices.show', $entry)->with('ok', "Saved: {$n['added']} added, {$n['changed']} changed, {$n['removed']} removed. They reach the POS once a package is published.");
    }
}
