<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\Site;
use App\Services\Audit;
use App\Services\ComboEngine;
use App\Services\CustomerCategories;
use App\Services\EReceipts;
use App\Services\LoyaltyChains;
use App\Services\LoyaltyEvents;
use App\Services\Messaging\Messenger;
use App\Services\Messaging\WebhookService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Combos, customer categories, guest messaging (log, e-receipts, webhooks) and chains. */
class LoyaltyHubController extends Controller
{
    use GuardsForm;

    private function can(Request $r): bool
    {
        return $r->user()->allows('loyalty.manage');
    }

    // ------------------------------------------------------------ combos

    public function combos(Request $r)
    {
        $runs = DB::table('combo_allocations')->where('status', 'applied')->selectRaw('combo_id, sum(times) n, sum(saving_cents) saved')->groupBy('combo_id')->get()->keyBy('combo_id');

        return view('loyalty.combos', ['combos' => DB::table('combos')->orderByRaw("status = 'active' desc")->orderBy('priority')->get(), 'runs' => $runs, 'can' => $this->can($r), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'chains' => DB::table('loyalty_chains')->pluck('name', 'id')]);
    }

    public function comboSave(Request $r, ComboEngine $svc, ?int $id = null)
    {
        $r->validate(['code' => ['required', 'string', 'max:30'], 'name' => ['required', 'string', 'max:100'], 'price' => ['required', 'numeric', 'min:0.01']]);

        return $this->guard(function () use ($r, $svc, $id) {
            $list = fn ($v) => array_values(array_filter(array_map('trim', explode(',', (string) $v))));
            $groups = [];
            foreach ((array) $r->input('groups', []) as $g) {
                if (trim((string) ($g['skus'] ?? '').(string) ($g['categories'] ?? '')) !== '') {
                    $groups[] = ['name' => $g['name'] ?? '', 'skus' => $list($g['skus'] ?? ''), 'categories' => $list($g['categories'] ?? ''), 'qty' => $g['qty'] ?? 1];
                }
            }
            $c = $svc->save($r->user(), $id ? DB::table('combos')->find($id) : null, $r->only(['code', 'name', 'priority', 'max_per_order', 'starts_on', 'ends_on', 'site_ids', 'chain_id']) + ['price_cents' => (int) round((float) $r->input('price') * 100),
                'groups' => $groups, 'auto' => $r->boolean('auto'), 'order_types' => $list($r->input('order_types', ''))]);

            return back()->with('ok', "Saved {$c->code} as version {$c->version}. It stays a draft until you switch it on.");
        });
    }

    public function comboStatus(Request $r, ComboEngine $svc, int $id)
    {
        return $this->guard(function () use ($r, $svc, $id) {
            $svc->setStatus($r->user(), $id, (string) $r->input('status'));

            return back()->with('ok', 'Done.');
        });
    }

    // ------------------------------------------------------------ categories

    public function categories(Request $r)
    {
        $cats = DB::table('customer_categories')->orderBy('name')->get()->map(function ($c) {
            $c->members = DB::table('customer_category_members')->where('category_id', $c->id)->whereNull('ended_at')->count();

            return $c;
        });

        return view('loyalty.categories', ['cats' => $cats, 'can' => $this->can($r)]);
    }

    public function categorySave(Request $r, CustomerCategories $svc)
    {
        $in = $r->validate(['code' => ['required', 'string', 'max:30'], 'name' => ['required', 'string', 'max:80'], 'group' => ['nullable', 'string', 'max:30']]);

        return $this->guard(function () use ($r, $svc, $in) {
            $svc->create($r->user(), $in['code'], $in['name'], $in['group'] ?? null);

            return back()->with('ok', 'Category created.');
        });
    }

    public function categoryMember(Request $r, CustomerCategories $svc)
    {
        $in = $r->validate(['code' => ['required', 'string'], 'numbers' => ['required', 'string', 'max:5000'], 'do' => ['required', 'in:assign,exclude'], 'reason' => ['nullable', 'string', 'max:200']]);

        return $this->guard(function () use ($r, $svc, $in) {
            $this->can($r) || throw new ApiError('You may not change categories.', 'FORBIDDEN', 403);
            $n = 0;
            $miss = [];
            foreach (array_filter(array_map('trim', preg_split('/[\s,;]+/', $in['numbers']) ?: [])) as $num) {
                $c = Customer::where('number', $num)->first();
                if (! $c) {
                    $miss[] = $num;
                    continue;
                }
                ($in['do'] === 'assign' ? $svc->assign($c, $in['code'], 'manual', null, $in['reason'] ?? null) : $svc->exclude($c, $in['code'], 'manual', null, $in['reason'] ?? null)) && $n++;
            }
            Audit::record('category.'.$in['do'], 'customer_category', $in['code'], null, ['changed' => $n, 'missing' => $miss], $in['reason'] ?? null, null, $r->user()->id);

            return back()->with('ok', "$n guest(s) changed.".($miss ? ' Not found: '.implode(', ', array_slice($miss, 0, 10)).'.' : ''));
        });
    }

    // ------------------------------------------------------------ messaging

    public function messages(Request $r)
    {
        $q = DB::table('outbound_messages')->when($r->filled('status'), fn ($x) => $x->where('status', $r->query('status')))->when($r->filled('channel'), fn ($x) => $x->where('channel', $r->query('channel')))->orderByDesc('id')->limit(200)->get();
        $count = DB::table('outbound_messages')->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status');
        $hooks = DB::table('webhook_subscriptions')->orderBy('id')->get();
        $deliveries = DB::table('webhook_deliveries as d')->join('webhook_subscriptions as s', 's.id', '=', 'd.subscription_id')->orderByDesc('d.id')->limit(60)->get(['d.*', 's.name']);

        return view('loyalty.messages', ['messages' => $q, 'count' => $count, 'settings' => EReceipts::settings(), 'can' => $this->can($r), 'hooks' => $hooks, 'deliveries' => $deliveries, 'events' => LoyaltyEvents::EVENTS,
            'suppressed' => DB::table('message_suppressions')->orderByDesc('id')->limit(50)->get(), 'secret' => session('webhook_secret'), 'integrations' => \App\Models\Integration::whereIn('adapter', ['sms_africastalking', 'whatsapp_cloud', 'sms', 'whatsapp'])->get(['code', 'name', 'adapter', 'status'])]);
    }

    public function messageRequeue(Request $r, Messenger $m, int $id)
    {
        $this->can($r) || abort(403);
        $m->requeue($id);

        return back()->with('ok', 'Queued again.');
    }

    public function messageTest(Request $r, Messenger $m)
    {
        $in = $r->validate(['channel' => ['required', 'in:sms,whatsapp'], 'to' => ['required', 'string', 'max:40']]);
        $this->can($r) || abort(403);
        $res = $m->queue($in['channel'], 'test', $in['to'], 'MensaOS test message. If you can read this, messaging works.', 'test:'.now()->format('YmdHis').':'.random_int(100, 999));

        return back()->with('ok', $res === 'queued' ? 'Test message queued; it goes out within a minute.' : 'Not queued: '.$res.'.');
    }

    public function eceiptSave(Request $r)
    {
        $in = $r->validate(['channel' => ['required', 'in:whatsapp,sms'], 'template' => ['nullable', 'string', 'max:80', 'regex:/^[a-z0-9_]*$/']]);
        $this->can($r) || abort(403);
        Setting::put('eceipt', ['enabled' => $r->boolean('enabled'), 'channel' => $in['channel'], 'fallback_sms' => $r->boolean('fallback_sms'), 'template' => (string) ($in['template'] ?? ''), 'show_items' => $r->boolean('show_items')]);
        Audit::record('eceipt.settings', 'setting', 'eceipt', null, ['channel' => $in['channel']], null, null, $r->user()->id);

        return back()->with('ok', 'E-receipt settings saved.');
    }

    public function suppress(Request $r)
    {
        $in = $r->validate(['channel' => ['required', 'in:sms,whatsapp'], 'address' => ['required', 'string', 'max:40'], 'reason' => ['nullable', 'string', 'max:100']]);
        $this->can($r) || abort(403);
        DB::table('message_suppressions')->insertOrIgnore(['channel' => $in['channel'], 'address' => \App\Services\Messaging\Phone::e164($in['address']) ?? $in['address'], 'reason' => $in['reason'] ?? 'Asked to stop', 'created_at' => now()]);

        return back()->with('ok', 'That number will not be messaged on '.$in['channel'].'.');
    }

    public function webhookCreate(Request $r, WebhookService $svc)
    {
        $in = $r->validate(['name' => ['required', 'string', 'max:80'], 'url' => ['required', 'url', 'max:300'], 'events' => ['nullable', 'array']]);

        return $this->guard(function () use ($r, $svc, $in) {
            $res = $svc->create($r->user(), $in['name'], $in['url'], $in['events'] ?? ['*']);

            return back()->with('ok', 'Webhook added. Copy the signing secret now; it is shown only once.')->with('webhook_secret', $res['secret']);
        });
    }

    public function webhookToggle(Request $r, WebhookService $svc, int $id)
    {
        return $this->guard(function () use ($r, $svc, $id) {
            $svc->toggle($r->user(), $id, $r->boolean('on'));

            return back()->with('ok', 'Done.');
        });
    }

    public function webhookReplay(Request $r, WebhookService $svc, int $id)
    {
        return $this->guard(function () use ($r, $svc, $id) {
            $svc->replay($r->user(), $id);

            return back()->with('ok', 'Queued to send again.');
        });
    }

    // ------------------------------------------------------------ chains

    public function chains(Request $r)
    {
        $svc = app(LoyaltyChains::class);
        $sites = Site::visibleTo($r->user())->orderBy('name')->get();
        $pick = $r->filled('site') ? $sites->firstWhere('id', (int) $r->query('site')) : null;

        return view('loyalty.chains', ['chains' => DB::table('loyalty_chains')->orderBy('name')->get(), 'sites' => $sites, 'can' => $this->can($r), 'pick' => $pick, 'impact' => $pick ? $svc->impact($pick) : null,
            'names' => DB::table('loyalty_chains')->pluck('name', 'id')]);
    }

    public function chainCreate(Request $r, LoyaltyChains $svc)
    {
        $in = $r->validate(['name' => ['required', 'string', 'max:80'], 'notes' => ['nullable', 'string', 'max:500']]);

        return $this->guard(function () use ($r, $svc, $in) {
            $svc->create($r->user(), $in['name'], $in['notes'] ?? null);

            return back()->with('ok', 'Chain created.');
        });
    }

    public function chainMove(Request $r, LoyaltyChains $svc)
    {
        $in = $r->validate(['site_id' => ['required', 'integer'], 'chain_id' => ['nullable', 'integer'], 'code' => ['required', 'string', 'max:30'], 'reason' => ['required', 'string', 'max:200']]);

        return $this->guard(function () use ($r, $svc, $in) {
            $svc->moveSite($r->user(), Site::visibleTo($r->user())->findOrFail($in['site_id']), $in['chain_id'] ?: null, $in['code'], $in['reason']);

            return redirect()->route('loyalty.chains')->with('ok', 'Store moved.');
        });
    }
}
