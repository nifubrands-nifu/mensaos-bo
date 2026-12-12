<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\CustomerExperience;
use App\Services\LoyaltyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Who may be sent a marketing message, and who among them fits a target: members who said yes on a channel, narrowed by tier, guest category, interest and recent visits. */
class MemberAudienceController extends Controller
{
    private const CAP = 5000;

    /** @return array{rows: list<array<string, mixed>>, total: int, capped: bool} */
    private function build(Request $r): array
    {
        $channel = array_key_exists((string) $r->query('channel'), CustomerExperience::CHANNELS) ? (string) $r->query('channel') : 'email';
        $kind = $channel === 'sms' || $channel === 'whatsapp' ? 'phone' : 'email';
        $q = DB::table('loyalty_accounts as a')->join('customers as c', 'c.id', '=', 'a.customer_id')->where('a.status', 'active')->where('c.status', 'active')->select('c.id', 'c.display_name', 'c.number', 'a.id as account_id');
        if ($r->filled('category')) {
            $q->whereIn('c.id', DB::table('customer_category_members as m')->join('customer_categories as k', 'k.id', '=', 'm.category_id')->where('k.code', (string) $r->query('category'))->whereNull('m.ended_at')->select('m.customer_id'));
        }
        if ($r->filled('interest')) {
            $q->whereIn('c.id', DB::table('customer_interests')->where('topic', (string) $r->query('interest'))->select('customer_id'));
        }
        if ($r->filled('site_id')) {
            $q->whereIn('c.id', DB::table('sales')->where('site_id', (int) $r->query('site_id'))->whereNotNull('customer_id')->select('customer_id'));
        }
        if ($r->filled('quiet_days')) {
            $since = now()->subDays(max(1, (int) $r->query('quiet_days')))->toDateString();
            $q->whereNotIn('c.id', DB::table('sales')->where('business_date', '>=', $since)->whereNotNull('customer_id')->select('customer_id'));
        }
        if ($r->filled('active_days')) {
            $since = now()->subDays(max(1, (int) $r->query('active_days')))->toDateString();
            $q->whereIn('c.id', DB::table('sales')->where('business_date', '>=', $since)->whereNotNull('customer_id')->select('customer_id'));
        }
        $cands = $q->orderBy('c.id')->limit(self::CAP + 1)->get();
        $capped = $cands->count() > self::CAP;
        $cands = $cands->take(self::CAP);
        $ids = $cands->pluck('id');
        $said = [];
        foreach (DB::table('consent_records')->whereIn('customer_id', $ids)->where('channel', $channel)->where('purpose', 'marketing')->orderBy('id')->get(['customer_id', 'granted']) as $c) {
            $said[$c->customer_id] = (bool) $c->granted;
        }
        $contacts = DB::table('customer_contacts')->whereIn('customer_id', $ids)->where('kind', $kind)->where('is_active', true)->orderBy('is_primary')->get(['customer_id', 'value'])->keyBy('customer_id');
        $tier = $r->query('tier');
        $loy = app(LoyaltyService::class);
        $rows = [];
        foreach ($cands as $c) {
            if (empty($said[$c->id]) || ($channel !== 'push' && ! isset($contacts[$c->id]))) {
                continue;
            }
            $t = $loy->tierFor((int) $c->account_id)['name'] ?? null;
            if ($tier && $t !== $tier) {
                continue;
            }
            $rows[] = ['number' => $c->number, 'name' => $c->display_name, 'tier' => $t, 'contact' => $channel === 'push' ? '(app notification)' : ($contacts[$c->id]->value ?? '')];
        }

        return ['rows' => $rows, 'total' => count($rows), 'capped' => $capped];
    }

    public function index(Request $r)
    {
        $res = $this->build($r);
        $rule = app(LoyaltyService::class)->ruleOn(now()->toDateString());

        return view('loyalty.audience', ['res' => $res, 'rows' => array_slice($res['rows'], 0, 100), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'tiers' => collect($rule?->tiers ?? [])->pluck('name')->all(),
            'cats' => DB::table('customer_categories')->orderBy('name')->get(['code', 'name']), 'topics' => CustomerExperience::topics(), 'channels' => CustomerExperience::CHANNELS, 'q' => $r->query()]);
    }

    public function csv(Request $r): StreamedResponse
    {
        $res = $this->build($r);

        return response()->streamDownload(function () use ($res) {
            $o = fopen('php://output', 'w');
            fputcsv($o, ['Member number', 'Name', 'Tier', 'Contact']);
            foreach ($res['rows'] as $x) {
                fputcsv($o, [$x['number'], $x['name'], $x['tier'], $x['contact']]);
            }
            fclose($o);
        }, 'marketing-audience-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv']);
    }
}
