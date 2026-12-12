<?php

namespace App\Services;

use App\Models\ConsentRecord;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\FeedbackForm;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedger;
use App\Models\Reservation;
use App\Models\Setting;
use App\Models\Site;
use App\Models\Venue;
use App\Models\WaitlistEntry;
use App\Models\Website;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * What the Customer Experience app shows a signed-in member beyond points: the places they can book, order, see events and leave feedback,
 * their own reservations, waiting-list places and past orders, a loyalty summary, their message choices and their privacy rights.
 * Everything here is scoped to the one member; nothing is read from another guest's record.
 */
class CustomerExperience
{
    public const FEATURES = ['booking' => 'Table booking', 'order' => 'Online ordering', 'events' => 'Events and tickets', 'feedback' => 'Feedback', 'waitlist' => 'Waiting list'];
    public const CHANNELS = ['email' => 'Email', 'sms' => 'SMS', 'whatsapp' => 'WhatsApp', 'push' => 'App notifications'];
    public const DEFAULT_TOPICS = ['Offers', 'Events', 'New menu', 'Live music', 'Brunch'];

    /** @return array<string, bool> */
    public static function enabledFeatures(): array
    {
        $saved = json_decode((string) Setting::get('member_experience_features'), true);
        $out = [];
        foreach (array_keys(self::FEATURES) as $k) {
            $out[$k] = is_array($saved) && array_key_exists($k, $saved) ? (bool) $saved[$k] : true;
        }

        return $out;
    }

    /** @return list<string> */
    public static function topics(): array
    {
        $raw = (string) Setting::get('member_interest_topics');
        $list = array_values(array_unique(array_filter(array_map(fn ($x) => mb_substr(trim($x), 0, 40), preg_split('/[\r\n,]+/', $raw) ?: []))));

        return $list ?: self::DEFAULT_TOPICS;
    }

    public static function privacyVersion(): string
    {
        return (string) (Setting::get('member_privacy_version') ?: '1');
    }

    public static function privacyNotice(): string
    {
        $t = trim((string) Setting::get('member_privacy_notice'));

        return $t !== '' ? $t : "We keep your name, contact details, visits, orders, reservations and points so we can run your membership and serve you better. "
            ."We only send you offers on the channels you choose below, and you can change that at any time. We do not sell your data. "
            ."You can download a copy of your data or ask us to delete your membership in the app. Ask the restaurant if you have questions.";
    }

    /** The ids of this member's customer records, including profiles that were merged into theirs. */
    public function ids(Customer $c): array
    {
        return Customer::where('id', $c->id)->orWhere('merged_into_id', $c->id)->pluck('id')->all();
    }

    /** The phone numbers this member owns, in every way a number may have been typed. @return list<string> */
    private function phones(array $ids): array
    {
        $out = [];
        foreach (CustomerContact::whereIn('customer_id', $ids)->whereIn('kind', ['phone', 'whatsapp'])->where('is_active', true)->pluck('normalized')->filter()->unique() as $n) {
            $out = array_merge($out, CustomerService::phoneVariants((string) $n));
        }

        return array_values(array_unique($out));
    }

    /** Reservations that are this member's: linked to them, booked with their phone number, or booked with their email. */
    private function mine(array $ids)
    {
        $emails = $this->emails($ids);
        $phones = $this->phones($ids);

        return Reservation::where(fn ($q) => $q->whereIn('customer_id', $ids)->when($emails, fn ($qq) => $qq->orWhereIn('email', $emails))->when($phones, fn ($qq) => $qq->orWhereIn('phone', $phones)));
    }

    private function emails(array $ids): array
    {
        return CustomerContact::whereIn('customer_id', $ids)->where('kind', 'email')->where('is_active', true)->pluck('normalized')->filter()->unique()->values()->all();
    }

    // ------------------------------------------------------------ the places and what they offer

    /** @return array<string, mixed> */
    public function place(string $code): array
    {
        $site = Site::where('code', strtoupper($code))->where('is_active', true)->first() ?? throw new ApiError('That place is not on the app.', 'NOT_FOUND', 404);
        $on = self::enabledFeatures();
        $book = $on['booking'] && (OnlineBookingService::settings($site)['enabled'] ?? false);
        $web = $on['order'] ? Website::where('site_id', $site->id)->where('is_active', true)->whereIn('mode', ['delivery', 'dine_in'])->orderBy('id')->first() : null;
        $form = $on['feedback'] ? FeedbackForm::where('is_active', true)->where(fn ($q) => $q->where('site_id', $site->id)->orWhereNull('site_id'))->orderByRaw('site_id is null')->orderBy('id')->first() : null;

        return ['code' => $site->code, 'name' => $site->name,
            'book_url' => $book ? '/book/'.$site->code : null,
            'order_url' => $web ? '/w/'.$web->slug.'?embed=1' : null,
            'events_url' => $on['events'] ? '/events/'.$site->code : null,
            'feedback_url' => $form ? '/f/'.$form->slug.'/embed' : null,
            'waitlist' => $on['waitlist']];
    }

    // ------------------------------------------------------------ reservations and the waiting list

    /** @return array{upcoming: list<array<string, mixed>>, past: list<array<string, mixed>>} */
    public function reservations(Customer $c): array
    {
        $rows = $this->mine($this->ids($c))
            ->orderByDesc('starts_at')->limit(60)->get();
        $sites = Site::whereIn('id', $rows->pluck('site_id')->unique())->get()->keyBy('id');
        $venues = Venue::whereIn('id', $rows->pluck('venue_id')->filter()->unique())->pluck('name', 'id');
        $upcoming = [];
        $past = [];
        foreach ($rows as $r) {
            $s = $sites[$r->site_id] ?? null;
            if (! $s) {
                continue;
            }
            $cut = (int) (OnlineBookingService::settings($s)['cancel_cutoff_min'] ?? 120);
            $local = $r->starts_at->copy()->timezone($s->timezone ?: 'UTC');
            $open = in_array($r->status, ['requested', 'confirmed', 'seated'], true) && $r->starts_at->gte(now()->subHours(3));
            $item = ['id' => $r->id, 'number' => $r->number, 'place' => $s->name, 'code' => $s->code, 'date' => $local->format('D j M Y'), 'time' => $local->format('H:i'),
                'party_size' => (int) $r->party_size, 'status' => $r->status, 'area' => $venues[$r->venue_id] ?? null, 'table' => $r->table_label, 'notes' => $r->notes,
                'can_cancel' => in_array($r->status, ['requested', 'confirmed'], true) && $r->starts_at->gte(now()->addMinutes($cut)),
                'manage_url' => $r->manage_token_hash ? OnlineBookingService::manageUrl($s, $r) : null];
            $open ? $upcoming[] = $item : $past[] = $item;
        }

        return ['upcoming' => array_reverse($upcoming), 'past' => array_slice($past, 0, 15)];
    }

    public function cancelReservation(Customer $c, int $id): void
    {
        $r = $this->mine($this->ids($c))->where('id', $id)->first()
            ?? throw new ApiError('We could not find that reservation.', 'NOT_FOUND', 404);
        app(OnlineBookingService::class)->cancelByGuest(Site::findOrFail($r->site_id), $r);
    }

    /** @return list<array<string, mixed>> */
    public function waitlist(Customer $c): array
    {
        $rows = WaitlistEntry::whereIn('customer_id', $this->ids($c))->whereIn('status', ['waiting', 'notified'])->orderBy('created_at')->get();
        $sites = Site::whereIn('id', $rows->pluck('site_id'))->pluck('name', 'id');

        return $rows->map(fn ($w) => ['id' => $w->id, 'place' => $sites[$w->site_id] ?? '', 'party_size' => (int) $w->party_size, 'status' => $w->status, 'quoted_minutes' => $w->quoted_minutes,
            'since' => $w->created_at->toIso8601String(), 'ahead' => WaitlistEntry::where('site_id', $w->site_id)->where('status', 'waiting')->where('id', '<', $w->id)->count()])->all();
    }

    public function joinWaitlist(Customer $c, string $code, int $party, ?string $notes): WaitlistEntry
    {
        self::enabledFeatures()['waitlist'] || throw new ApiError('The waiting list is not on here.', 'NOT_ENABLED', 404);
        $site = Site::where('code', strtoupper($code))->where('is_active', true)->first() ?? throw new ApiError('That place is not on the app.', 'NOT_FOUND', 404);
        ($party >= 1 && $party <= 20) || throw new ApiError('Choose a party of 1 to 20.', 'VALIDATION_FAILED', 422);
        $ids = $this->ids($c);
        $open = WaitlistEntry::where('site_id', $site->id)->whereIn('customer_id', $ids)->whereIn('status', ['waiting', 'notified'])->first();
        if ($open) {
            return $open;
        }
        $phone = CustomerContact::whereIn('customer_id', $ids)->where('kind', 'phone')->where('is_active', true)->orderByDesc('is_primary')->value('value');
        $e = WaitlistEntry::create(['site_id' => $site->id, 'customer_id' => $c->id, 'guest_name' => mb_substr((string) $c->display_name, 0, 100), 'phone' => $phone ? mb_substr($phone, 0, 40) : null,
            'party_size' => $party, 'notes' => $notes ? mb_substr(trim($notes), 0, 255) : 'Joined from the app', 'status' => 'waiting']);
        Audit::record('waitlist.join', 'waitlist_entry', $e->id, null, ['customer' => $c->number, 'via' => 'member app', 'party' => $party]);

        return $e;
    }

    public function leaveWaitlist(Customer $c, int $id): void
    {
        $e = WaitlistEntry::where('id', $id)->whereIn('customer_id', $this->ids($c))->whereIn('status', ['waiting', 'notified'])->first() ?? throw new ApiError('We could not find that place in the line.', 'NOT_FOUND', 404);
        $e->update(['status' => 'left', 'closed_at' => now()]);
    }

    // ------------------------------------------------------------ purchase history

    /** @return array{items: list<array<string, mixed>>, next: ?int, tickets: list<array<string, mixed>>} */
    public function orders(Customer $c, ?int $before, int $limit = 20): array
    {
        $ids = $this->ids($c);
        $rows = DB::table('sales')->whereIn('customer_id', $ids)->where('status', 'closed')->when($before, fn ($q) => $q->where('id', '<', $before))->orderByDesc('id')->limit($limit + 1)->get(['id', 'site_id', 'order_type', 'business_date', 'closed_at', 'total_cents', 'refunded_cents', 'currency']);
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $sites = Site::whereIn('id', $rows->pluck('site_id')->unique())->pluck('name', 'id');
        $lines = DB::table('sale_lines')->whereIn('sale_id', $rows->pluck('id'))->get(['sale_id', 'name', 'qty'])->groupBy('sale_id');
        $acct = LoyaltyAccount::where('customer_id', $c->id)->value('id');
        $pts = $acct ? LoyaltyLedger::where('loyalty_account_id', $acct)->whereIn('sale_id', $rows->pluck('id'))->selectRaw('sale_id, sum(points) p')->groupBy('sale_id')->pluck('p', 'sale_id') : collect();

        $tickets = $before ? [] : DB::table('ticket_orders as o')->join('events as e', 'e.id', '=', 'o.event_id')->whereIn('o.customer_id', $ids)->whereIn('o.status', ['paid', 'refunded'])->orderByDesc('o.id')->limit(20)
            ->get(['o.id', 'o.number', 'o.total_cents', 'o.status', 'o.points_redeemed', 'o.created_at', 'e.name as event', 'e.starts_at'])
            ->map(fn ($t) => ['number' => $t->number, 'event' => $t->event, 'when' => substr((string) $t->starts_at, 0, 10), 'total_cents' => (int) $t->total_cents, 'status' => $t->status, 'points_used' => (int) $t->points_redeemed])->all();

        return ['items' => $rows->map(fn ($s) => ['id' => $s->id, 'place' => $sites[$s->site_id] ?? '', 'date' => substr((string) ($s->business_date ?: $s->closed_at), 0, 10), 'type' => $s->order_type,
            'total_cents' => (int) $s->total_cents - (int) $s->refunded_cents, 'currency' => $s->currency, 'points' => (int) ($pts[$s->id] ?? 0),
            'lines' => collect($lines[$s->id] ?? [])->take(6)->map(fn ($l) => rtrim(rtrim(number_format((float) $l->qty, 3, '.', ''), '0'), '.').' × '.$l->name)->all()])->all(), 'next' => $more ? $rows->last()->id : null, 'tickets' => $tickets];
    }

    // ------------------------------------------------------------ loyalty summary

    /** @return array<string, mixed> */
    public function loyalty(Customer $c): array
    {
        $acct = LoyaltyAccount::where('customer_id', $c->id)->firstOrFail();
        $loy = app(LoyaltyService::class);
        $rule = $loy->ruleOn(now()->toDateString());
        $balance = $loy->balance($acct);
        $earned = $loy->earnedLast12Months($acct->id);
        $tier = $loy->tierFor($acct->id);
        $tiers = collect($rule?->tiers ?? [])->map(fn ($t) => ['name' => $t['name'], 'from_points' => (int) $t['from_points'], 'multiplier_pct' => (int) ($t['multiplier_pct'] ?? 100),
            'reached' => $earned >= (int) $t['from_points'], 'current' => ($tier['name'] ?? null) === $t['name']])->values()->all();
        $soon = LoyaltyLedger::where('loyalty_account_id', $acct->id)->where('points', '>', 0)->whereNotNull('expires_on')->whereBetween('expires_on', [now()->toDateString(), now()->addDays(60)->toDateString()])->sum('points');
        $cats = DB::table('customer_category_members as m')->join('customer_categories as k', 'k.id', '=', 'm.category_id')->whereIn('m.customer_id', $this->ids($c))->whereNull('m.ended_at')
            ->where(fn ($q) => $q->whereNull('m.effective_to')->orWhere('m.effective_to', '>=', now()->toDateString()))->pluck('k.name')->unique()->values()->all();
        $cur = Site::where('is_active', true)->orderBy('id')->value('currency') ?: 'KES';

        return ['points' => $balance, 'currency' => $cur, 'tier' => $tier['name'] ?? null, 'tiers' => $tiers, 'categories' => $cats, 'earned_12m' => $earned,
            'earn' => $rule ? ['unit_cents' => (int) $rule->earn_unit_cents, 'points_per_unit' => (int) $rule->points_per_unit, 'multiplier_pct' => (int) ($tier['multiplier_pct'] ?? 100)] : null,
            'redeem' => $rule ? ['point_value_cents' => (int) $rule->redeem_value_cents, 'min_points' => (int) ($rule->min_redeem_points ?? 0), 'worth_cents' => $balance * (int) $rule->redeem_value_cents,
                'can_redeem' => $balance >= (int) ($rule->min_redeem_points ?? 0) && $balance > 0] : null,
            'expiring_points' => (int) $soon, 'expiry_months' => $rule?->expiry_months];
    }

    // ------------------------------------------------------------ message choices (marketing opt in and out)

    /** @return array{channels: array<string, bool>, interests: list<string>, topics: list<string>} */
    public function preferences(Customer $c): array
    {
        $now = app(CustomerService::class)->consentNow($c->id);
        $ch = [];
        foreach (array_keys(self::CHANNELS) as $k) {
            $ch[$k] = (bool) ($now["$k.marketing"] ?? false);
        }

        return ['channels' => $ch, 'interests' => DB::table('customer_interests')->where('customer_id', $c->id)->orderBy('topic')->pluck('topic')->all(), 'topics' => self::topics()];
    }

    /** @param array<string, bool>|null $channels @param list<string>|null $interests */
    public function setPreferences(Customer $c, ?array $channels, ?array $interests): void
    {
        $portal = app(MemberPortal::class);
        foreach ($channels ?? [] as $k => $on) {
            if (array_key_exists($k, self::CHANNELS)) {
                $portal->consent($c, $k, 'marketing', (bool) $on);
            }
        }
        if ($interests !== null) {
            $allowed = self::topics();
            $keep = array_values(array_unique(array_filter($interests, fn ($t) => in_array($t, $allowed, true))));
            DB::table('customer_interests')->where('customer_id', $c->id)->whereNotIn('topic', $keep ?: [''])->delete();
            foreach ($keep as $t) {
                DB::table('customer_interests')->updateOrInsert(['customer_id' => $c->id, 'topic' => $t], ['updated_at' => now(), 'created_at' => now()]);
            }
            Audit::record('customer.interests', 'customer', $c->id, null, ['topics' => $keep, 'via' => 'member app']);
        }
    }

    // ------------------------------------------------------------ data protection

    /** @return array<string, mixed> */
    public function privacy(Customer $c): array
    {
        $accepted = ConsentRecord::where('customer_id', $c->id)->where('channel', 'app')->where('purpose', 'privacy_notice')->where('granted', true)->orderByDesc('id')->first();
        $log = ConsentRecord::where('customer_id', $c->id)->orderByDesc('id')->limit(30)->get(['channel', 'purpose', 'granted', 'created_at', 'evidence'])
            ->map(fn ($r) => ['what' => $r->channel.' '.str_replace('_', ' ', $r->purpose), 'granted' => (bool) $r->granted, 'at' => $r->created_at->toIso8601String()])->all();

        return ['notice' => self::privacyNotice(), 'version' => self::privacyVersion(), 'accepted_version' => $accepted?->evidence, 'accepted_at' => $accepted?->created_at?->toIso8601String(), 'log' => $log];
    }

    public function acceptPrivacy(Customer $c): void
    {
        ConsentRecord::create(['customer_id' => $c->id, 'channel' => 'app', 'purpose' => 'privacy_notice', 'granted' => true, 'source' => 'web', 'evidence' => self::privacyVersion()]);
        Audit::record('customer.consent', 'customer', $c->id, null, ['channel' => 'app', 'purpose' => 'privacy_notice', 'version' => self::privacyVersion(), 'source' => 'web']);
    }

    /** Everything we hold about the member that they are entitled to see, as plain data. @return array<string, mixed> */
    public function exportData(Customer $c): array
    {
        $ids = $this->ids($c);
        $acct = LoyaltyAccount::where('customer_id', $c->id)->first();
        Audit::record('customer.export', 'customer', $c->id, null, ['via' => 'member app']);

        return ['exported_at' => now()->toIso8601String(), 'business' => config('app.name'),
            'profile' => ['number' => $c->number, 'name' => $c->display_name, 'birthday' => $c->birthday?->toDateString()],
            'contacts' => CustomerContact::whereIn('customer_id', $ids)->get(['kind', 'value', 'is_primary'])->map(fn ($x) => $x->only(['kind', 'value', 'is_primary']))->all(),
            'consents' => ConsentRecord::whereIn('customer_id', $ids)->orderBy('id')->get(['channel', 'purpose', 'granted', 'source', 'created_at'])->map(fn ($r) => ['channel' => $r->channel, 'purpose' => $r->purpose, 'granted' => (bool) $r->granted, 'at' => $r->created_at->toIso8601String()])->all(),
            'interests' => DB::table('customer_interests')->where('customer_id', $c->id)->pluck('topic')->all(),
            'loyalty' => $acct ? ['points' => app(LoyaltyService::class)->balance($acct), 'enrolled_on' => $acct->enrolled_on?->toDateString(),
                'ledger' => LoyaltyLedger::where('loyalty_account_id', $acct->id)->orderBy('id')->get(['type', 'points', 'created_at'])->map(fn ($l) => ['type' => $l->type, 'points' => (int) $l->points, 'at' => $l->created_at->toIso8601String()])->all()] : null,
            'reservations' => array_merge($this->reservations($c)['upcoming'], $this->reservations($c)['past']),
            'orders' => $this->orders($c, null, 200)['items']];
    }
}
