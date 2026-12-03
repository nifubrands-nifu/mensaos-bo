<?php

namespace App\Http\Controllers;

use App\Models\ConfigEntry;
use App\Services\ConfigService;
use App\Services\MenuPricingService;
use App\Services\PriceListService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Menu items as a tree with cost, food cost %, mark-up and profit; bulk price changes; the food cost simulator. */
class MenuPricingController extends Controller
{
    public function __construct(private readonly MenuPricingService $svc, private readonly PriceListService $prices, private readonly ConfigService $config) {}

    private function list(Request $r, ?string $code): ?ConfigEntry
    {
        $lists = $this->svc->lists();
        $mine = $r->user()->siteIds();
        $lists = $lists->filter(fn ($l) => $mine === null || empty($l->site_ids) || array_intersect($l->site_ids, $mine))->values();

        return $lists->firstWhere('code', $code) ?? $lists->first();
    }

    public function tree(Request $r)
    {
        $list = $this->list($r, $r->input('list'));
        $rows = $this->svc->rows($list, null, $r->input('q'));
        $t = $this->svc->tree($rows);

        return view('costing.menu', ['tree' => $t['tree'], 'all' => $t['all'], 'list' => $list, 'lists' => $this->svc->lists(), 'q' => (string) $r->input('q', ''), 'semi' => $this->svc->semiFinished(), 'rounding' => PriceListService::ROUNDING,
            'canEdit' => $r->user()->allows('config.edit') && $list && $this->config->canTouch($r->user(), $list), 'u' => $r->user()]);
    }

    /** Preview (do=preview) or make (do=apply) a change to the chosen items' prices. */
    public function bulk(Request $r)
    {
        $list = $this->list($r, $r->input('list'));
        abort_unless($list && $this->config->canTouch($r->user(), $list), 403);
        $in = (array) $r->input('bulk', []);
        $picked = array_values(array_filter((array) $r->input('pick', []), 'is_string'));
        if (! $picked) {
            return back()->withErrors(['bulk' => 'Tick the items (or a whole category) to change.'])->withInput();
        }
        $in['exact'] = $picked;
        $apply = $r->input('do') === 'apply';
        try {
            $res = $this->prices->bulk($r->user(), $list, $in, $apply);
        } catch (ValidationException $e) {
            return back()->withErrors(['bulk' => collect($e->errors())->flatten()->first()])->withInput();
        } catch (ApiError $e) {
            return back()->withErrors(['bulk' => $e->getMessage()])->withInput();
        }
        if ($apply) {
            return redirect()->route('menupricing.tree', ['list' => $list->code])->with('ok', count($res['changes']).' price(s) changed on '.$list->name.'. They reach the POS once a package is published.');
        }
        $names = collect($this->svc->rows($list))->mapWithKeys(fn ($x) => [mb_strtolower($x['sku']).'|'.mb_strtolower((string) $x['size']) => $x['name']]);

        return view('costing.menu_bulk', ['res' => $res, 'list' => $list, 'in' => $in, 'picked' => $picked, 'names' => $names, 'rounding' => PriceListService::ROUNDING]);
    }

    public function simulator(Request $r)
    {
        $list = $this->list($r, $r->input('list'));
        $in = (array) $r->input('sim', []);
        $out = null;
        $err = null;
        if ($r->boolean('run') && $list) {
            try {
                $out = $this->svc->simulate($list, $in);
            } catch (ValidationException $e) {
                $err = collect($e->errors())->flatten()->first();
            }
        }

        return view('costing.simulator', ['list' => $list, 'lists' => $this->svc->lists(), 'in' => $in, 'out' => $out, 'err' => $err, 'ingredients' => $this->svc->ingredients(), 'policies' => MenuPricingService::POLICIES,
            'semi' => $this->svc->semiFinished(), 'canEdit' => $r->user()->allows('config.edit') && $list && $this->config->canTouch($r->user(), $list)]);
    }

    /** Puts the simulated prices on the price list (only the rows whose price would change). */
    public function applySimulation(Request $r)
    {
        $list = $this->list($r, $r->input('list'));
        abort_unless($list && $this->config->canTouch($r->user(), $list), 403);
        try {
            $out = $this->svc->simulate($list, (array) $r->input('sim', []));
        } catch (ValidationException $e) {
            return back()->withErrors(['sim' => collect($e->errors())->flatten()->first()]);
        }
        $new = [];
        foreach ($out['rows'] as $x) {
            if ($x['changed'] && $x['price_key']) {
                $new[$x['price_key']] = $x['after']['price_cents'] / 100;
            }
        }
        $n = $this->svc->applyPrices($r->user(), $list, $new, 'simulator: '.($out['sum']['policy']));

        return redirect()->route('menupricing.tree', ['list' => $list->code])->with('ok', $n.' price(s) changed on '.$list->name.'. They reach the POS once a package is published.');
    }
}
