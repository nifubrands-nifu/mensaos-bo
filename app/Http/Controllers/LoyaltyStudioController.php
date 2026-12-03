<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Customer;
use App\Models\LoyaltyCampaign;
use App\Models\Site;
use App\Models\StoreBrand;
use App\Services\LoyaltyCampaigns;
use App\Services\StoreBranding;
use Illuminate\Http\Request;

/** Loyalty studio: the campaigns that reward guests, and how each store looks in the guest app. */
class LoyaltyStudioController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly LoyaltyCampaigns $svc, private readonly StoreBranding $brands) {}

    public function index()
    {
        $runs = \Illuminate\Support\Facades\DB::table('loyalty_campaign_runs')->where('status', 'applied')->selectRaw('campaign_id, count(*) n, sum(discount_cents) disc, sum(bonus_points) pts')->groupBy('campaign_id')->get()->keyBy('campaign_id');

        return view('loyalty.campaigns', ['campaigns' => LoyaltyCampaign::orderByRaw("status = 'active' desc")->orderBy('priority')->get(), 'runs' => $runs, 'can' => request()->user()->allows('loyalty.manage'), 'sim' => session('sim')]);
    }

    public function form(?LoyaltyCampaign $campaign = null)
    {
        return view('loyalty.campaign_form', ['c' => $campaign, 'sites' => Site::visibleTo(request()->user())->orderBy('name')->get(), 'conditions' => LoyaltyCampaigns::CONDITIONS, 'actions' => LoyaltyCampaigns::ACTIONS]);
    }

    /** Turns the form's comma lists into the arrays the engine wants. @return array<string, mixed> */
    private function definition(Request $r): array
    {
        $list = fn ($v) => array_values(array_filter(array_map('trim', explode(',', (string) $v)), fn ($x) => $x !== ''));
        $conds = [];
        foreach ((array) $r->input('conditions', []) as $c) {
            if (empty($c['type'])) {
                continue;
            }
            $c['in'] = $list($c['in'] ?? '');
            $c['skus'] = $list($c['skus'] ?? '');
            $c['categories'] = $list($c['categories'] ?? '');
            $c['codes'] = $list($c['codes'] ?? '');
            $c['days'] = in_array($c['type'], ['happy_hour', 'schedule'], true) ? $list($c['days'] ?? '') : ($c['days'] ?? null);
            if ($c['type'] === 'order_amount' || $c['type'] === 'points_balance') {
                $c['value'] = $c['type'] === 'order_amount' ? (int) round((float) str_replace(',', '', (string) ($c['value'] ?? 0)) * 100) : (int) ($c['value'] ?? 0);
            }
            $conds[] = $c;
        }
        $acts = [];
        foreach ((array) $r->input('actions', []) as $a) {
            if (empty($a['type'])) {
                continue;
            }
            $a['skus'] = $list($a['skus'] ?? '');
            $a['categories'] = $list($a['categories'] ?? '');
            if (in_array($a['type'], ['discount_amount', 'surcharge_amount'], true)) {
                $a['value'] = (int) round((float) str_replace(',', '', (string) ($a['value'] ?? 0)) * 100);
            }
            if (in_array($a['type'], ['topup_account', 'auto_topup', 'item_discount'], true)) {
                $a['amount'] = (int) round((float) str_replace(',', '', (string) ($a['amount'] ?? 0)) * 100);
            }
            if (isset($a['max_cents']) && $a['max_cents'] !== '') {
                $a['max_cents'] = (int) round((float) str_replace(',', '', (string) $a['max_cents']) * 100);
            }
            $acts[] = $a;
        }

        return ['mode' => $r->input('mode'), 'conditions' => $conds, 'actions' => $acts];
    }

    public function save(Request $r, ?LoyaltyCampaign $campaign = null)
    {
        $r->validate(['code' => ['required', 'string', 'max:30'], 'name' => ['required', 'string', 'max:100']]);

        return $this->guard(function () use ($r, $campaign) {
            $c = $this->svc->save($r->user(), $campaign, $r->only(['code', 'name', 'description', 'priority', 'stack_group', 'exclusive', 'starts_on', 'ends_on', 'site_ids', 'chain_id']) + ['definition' => $this->definition($r)]);

            return redirect()->route('loyalty.campaigns')->with('ok', "Saved {$c->code} as version {$c->version}. It stays a draft until you switch it on.");
        });
    }

    public function status(Request $r, LoyaltyCampaign $campaign)
    {
        return $this->guard(function () use ($r, $campaign) {
            $this->svc->setStatus($r->user(), $campaign, (string) $r->input('status'));

            return back()->with('ok', 'Campaign is now '.$campaign->fresh()->status.'.');
        });
    }

    /** What would these campaigns do for this order? Nothing is saved. */
    public function simulate(Request $r)
    {
        $in = $r->validate(['site_id' => ['required', 'exists:sites,id'], 'guest' => ['nullable', 'string', 'max:60'], 'order_type' => ['nullable', 'string', 'max:20'], 'total' => ['required', 'numeric', 'min:0'],
            'lines' => ['nullable', 'string', 'max:3000'], 'at' => ['nullable', 'date']]);
        $site = Site::visibleTo($r->user())->findOrFail($in['site_id']);
        $guest = ! empty($in['guest']) ? Customer::where('number', trim($in['guest']))->first() : null;
        $lines = [];
        foreach (preg_split('/\r?\n/', (string) ($in['lines'] ?? '')) ?: [] as $l) {
            $p = array_map('trim', explode(',', $l));
            $p[0] !== '' && $lines[] = ['sku' => $p[0], 'category' => $p[1] ?? '', 'qty' => (float) ($p[2] ?? 1)];
        }
        $defs = $r->boolean('include_inactive')
            ? LoyaltyCampaign::where('status', '!=', 'archived')->orderBy('priority')->get()->map(fn ($c) => ['id' => $c->id, 'code' => $c->code, 'name' => $c->name, 'version' => $c->version, 'stack_group' => $c->stack_group, 'exclusive' => $c->exclusive, 'definition' => $c->definition])->all()
            : null;
        $res = $this->svc->evaluate($site, $guest, ['order_type' => $in['order_type'] ?? null, 'total_cents' => (int) round((float) $in['total'] * 100), 'lines' => $lines, 'at' => $in['at'] ?? null], $defs);

        return redirect()->route('loyalty.campaigns')->with('sim', $res + ['guest' => $guest?->display_name, 'currency' => $site->currency]);
    }

    // ------------------------------------------------------------ store branding for the guest app

    public function brand()
    {
        $u = request()->user();
        $sites = Site::visibleTo($u)->orderBy('name')->get();

        return view('loyalty.brand', ['sites' => $sites, 'brands' => StoreBrand::whereIn('site_id', $sites->pluck('id'))->get()->keyBy('site_id'), 'can' => $u->allows('settings.manage')]);
    }

    public function brandSave(Request $r, Site $site)
    {
        Site::visibleTo($r->user())->findOrFail($site->id);
        $in = $r->validate(['display_name' => ['nullable', 'string', 'max:80'], 'tagline' => ['nullable', 'string', 'max:140'], 'welcome_text' => ['nullable', 'string', 'max:400'],
            'primary_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'], 'accent_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'], 'logo' => ['nullable', 'file', 'max:2048'], 'hero' => ['nullable', 'file', 'max:12288']]);

        return $this->guard(function () use ($r, $site, $in) {
            $this->brands->save($r->user(), $site, $in + ['published' => $r->boolean('published')], $r->file('logo'), $r->file('hero'), $r->boolean('remove_logo'), $r->boolean('remove_hero'));

            return back()->with('ok', "{$site->name} saved. Guests open it at ".url('/app/member/').'?store='.rawurlencode($site->code));
        });
    }
}
