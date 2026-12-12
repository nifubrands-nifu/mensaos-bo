<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\OnlineOrder;
use App\Models\Site;
use App\Models\Website;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Orders placed on a website: pricing, delivery zone and fee, payment, and the hand-over to the till. */
class OnlineOrderService
{
    public const RULE_DEFAULTS = ['accepting' => true, 'delivery' => true, 'pickup' => true, 'min_order' => 0, 'lead_minutes' => 30, 'auto_settle' => true, 'etims' => false, 'last_order_minutes' => 0];

    public function __construct(private readonly OnlineMenuService $menus) {}

    public static function rules(Website $w): array
    {
        return array_replace(self::RULE_DEFAULTS, array_filter($w->rules ?? [], fn ($v) => $v !== null && $v !== ''));
    }

    // ------------------------------------------------------------------ opening hours

    public const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /**
     * Is the outlet open for website orders now? Opening hours are the outlet's own (its time zone), nothing to do with till shifts.
     * No hours saved means always open; once any day has hours, a day without them is closed. A closing time before the opening time runs past midnight.
     * Orders stop `last_order_minutes` before closing.
     *
     * @return array{open: bool, message: ?string}
     */
    public static function status(Website $w, ?\Illuminate\Support\Carbon $at = null): array
    {
        $hours = array_filter((array) (self::rules($w)['hours'] ?? []), fn ($d) => ! empty($d['open']) && ! empty($d['close']));
        if (! $hours) {
            return ['open' => true, 'message' => null];
        }
        $now = ($at ?? now())->copy()->setTimezone($w->site->timezone ?: 'UTC');
        $min = static fn (string $t) => ((int) substr($t, 0, 2)) * 60 + (int) substr($t, 3, 2);
        $cut = (int) self::rules($w)['last_order_minutes'];
        $t = $now->hour * 60 + $now->minute;
        foreach ([0, -1] as $back) {   // today's window, then yesterday's if it ran past midnight
            $day = (string) $now->copy()->addDays($back)->isoWeekday();
            $d = $hours[$day] ?? null;
            if (! $d) {
                continue;
            }
            [$o, $c] = [$min($d['open']), $min($d['close'])];
            $over = $c <= $o;
            $end = $over ? $c + 1440 : $c;
            $at = $back === 0 ? $t : $t + 1440;
            if ($back === -1 && ! $over) {
                continue;
            }
            if ($at >= $o && $at < $end - $cut) {
                return ['open' => true, 'message' => null];
            }
        }
        // when does it open next?
        for ($i = 0; $i < 8; $i++) {
            $day = (string) $now->copy()->addDays($i)->isoWeekday();
            $d = $hours[$day] ?? null;
            if ($d && ($i > 0 || $min($d['open']) > $t)) {
                return ['open' => false, 'message' => 'We are closed right now. We open '.($i === 0 ? 'today' : ($i === 1 ? 'tomorrow' : self::DAYS[(int) $day])).' at '.$d['open'].'.'];
            }
        }

        return ['open' => false, 'message' => 'We are closed right now.'];
    }

    // ------------------------------------------------------------------ tables (dine-in)

    /** @return list<array{section: string, tables: list<string>}> */
    public function tables(Site $site): array
    {
        return ConfigEntry::where('entity', 'floor_section')->where('is_active', true)->orderBy('name')->get()
            ->filter(fn ($s) => empty($s->site_ids) || in_array($site->id, array_map('intval', $s->site_ids), true))
            ->map(fn ($s) => ['section' => $s->name, 'tables' => FloorLabels::make($s->data ?? [])])->filter(fn ($s) => $s['tables'])->values()->all();
    }

    // ------------------------------------------------------------------ zones and fee

    /** @return \Illuminate\Support\Collection<int, ConfigEntry> */
    public function zones(Site $site)
    {
        return ConfigEntry::where('entity', 'delivery_zone')->where('is_active', true)->get()
            ->filter(fn ($z) => empty($z->site_ids) || in_array($site->id, array_map('intval', $z->site_ids), true))
            ->sortBy(fn ($z) => [(int) ($z->data['priority'] ?? 500), $z->name])->values();
    }

    /** The zone that serves a delivery point (coordinates first, then the district the guest typed), or null. */
    public function zoneFor(Site $site, ?float $lat, ?float $lng, ?string $district): ?ConfigEntry
    {
        foreach ($this->zones($site) as $z) {
            $d = $z->data ?? [];
            $shape = $d['shape'] ?? 'district';
            if ($shape === 'radius' && $lat !== null && $lng !== null && $site->latitude !== null && $site->longitude !== null && ! empty($d['radius_m'])
                && Geo::metres((float) $site->latitude, (float) $site->longitude, $lat, $lng) <= (float) $d['radius_m']) {
                return $z;
            }
            if ($shape === 'polygon' && $lat !== null && $lng !== null && ($pts = Geo::polygon((string) ($d['polygon'] ?? ''))) && count($pts) >= 3 && Geo::inside($lat, $lng, $pts)) {
                return $z;
            }
            if ($shape === 'district' && $district && in_array(mb_strtolower(trim($district)), array_map(fn ($a) => mb_strtolower(trim($a)), explode(',', (string) ($d['areas'] ?? ''))), true)) {
                return $z;
            }
        }

        return null;
    }

    /** The delivery fee for this zone and basket (the order amount decides: tiers, or free-over, or the flat fee), plus any peak surcharge. */
    public function feeFor(ConfigEntry $zone, float $subtotal, ?\Illuminate\Support\Carbon $at = null): float
    {
        $d = $zone->data ?? [];
        $tiers = trim((string) ($d['fee_tiers'] ?? '')) !== '' ? Geo::tiers((string) $d['fee_tiers']) : null;
        if ($tiers) {
            $fee = (float) $tiers[0][1];
            foreach ($tiers as [$from, $f]) {
                if ($subtotal >= $from) {
                    $fee = $f;
                }
            }
        } else {
            $fee = ($d['free_over'] ?? '') !== '' && $subtotal >= (float) $d['free_over'] ? 0.0 : (float) ($d['fee'] ?? 0);
        }
        $now = ($at ?? now())->format('H:i');
        $from = (string) ($d['peak_from'] ?? '');
        $to = (string) ($d['peak_to'] ?? '');
        if ($from !== '' && $to !== '' && ($from <= $to ? ($now >= $from && $now < $to) : ($now >= $from || $now < $to))) {
            $fee += (float) ($d['peak_extra'] ?? 0);
        }

        return $fee;
    }

    // ------------------------------------------------------------------ quote and place

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    /**
     * Check a guest's modifier choices against the groups the item really offers, and price them. A choice that is not offered, or a group chosen
     * too few or too many times, is refused: the website never trusts the browser's word.
     *
     * @param  list<array<string, mixed>>  $groups
     * @param  array<int, array{group?: string, option?: string}>  $picked
     * @return list<array{group: string, option: string, price: float}>
     */
    private function choices(array $groups, array $picked, string $item): array
    {
        $out = [];
        $count = [];
        foreach ($picked as $p) {
            $g = collect($groups)->first(fn ($x) => $x['code'] === (string) ($p['group'] ?? ''));
            $o = $g ? collect($g['options'])->first(fn ($x) => mb_strtolower($x['name']) === mb_strtolower((string) ($p['option'] ?? ''))) : null;
            $o || $this->fail('lines', 'One of the choices for '.$item.' is not available any more. Please check your basket.');
            isset($count[$g['code']][$o['name']]) && $this->fail('lines', 'A choice was repeated on '.$item.'.');
            $count[$g['code']][$o['name']] = true;
            $out[] = ['group' => $g['code'], 'group_name' => $g['name'], 'option' => $o['name'], 'price' => (float) $o['price']];
        }
        foreach ($groups as $g) {
            $n = count($count[$g['code']] ?? []);
            $n >= $g['min'] || $this->fail('lines', 'Choose '.($g['min'] === 1 ? 'one option' : 'at least '.$g['min'].' options').' for '.$g['name'].' on '.$item.'.');
            ($g['max'] === null || $n <= $g['max']) || $this->fail('lines', 'You can choose at most '.$g['max'].' for '.$g['name'].' on '.$item.'.');
        }

        return $out;
    }

    /** The till's out-of-stock list for an outlet: replaces the rows the till set earlier, leaves the ones set in the Back Office. */
    public function posSoldOut(\App\Models\Site $site, array $skus): int
    {
        $skus = collect($skus)->map(fn ($s) => mb_strtolower(trim((string) $s)))->filter()->unique()->take(2000)->values();
        \Illuminate\Support\Facades\DB::transaction(function () use ($site, $skus) {
            \App\Models\OnlineSoldout::where('site_id', $site->id)->where('source', 'pos')->whereNotIn('sku', $skus->all())->delete();
            foreach ($skus as $k) {
                \App\Models\OnlineSoldout::firstOrCreate(['site_id' => $site->id, 'sku' => $k, 'source' => 'pos'], ['note' => 'Out of stock at the till']);
            }
        });

        return $skus->count();
    }

    /**
     * Price a basket and, for delivery, find the zone and fee. Nothing is stored.
     *
     * @param  array<string, mixed>  $in  mode, lines[{sku,size,qty,note}], lat, lng, district, table
     * @return array{lines: list<array<string, mixed>>, subtotal: float, fee: float, total: float, zone: ?string, zone_name: ?string, min_order: float}
     */
    public function quote(Website $w, array $in, ?\App\Models\Customer $member = null): array
    {
        $r = self::rules($w);
        abort_unless($w->is_active && $w->mode !== 'qr_menu', 404);
        $r['accepting'] || $this->fail('form', 'We are not taking online orders right now.');
        $st = self::status($w);
        $st['open'] || $this->fail('form', $st['message']);
        $mode = (string) ($in['mode'] ?? '');
        if ($w->mode === 'dine_in') {
            $mode = 'dine_in';
        } elseif (! in_array($mode, ['delivery', 'pickup'], true) || ! $r[$mode]) {
            $this->fail('mode', 'Choose delivery or collection.');
        }
        $flat = [];
        foreach ($this->menus->menu($w)['categories'] as $c) {
            foreach ($c['items'] as $i) {
                foreach ($i['sizes'] as $s) {
                    $flat[$i['sku'].'|'.mb_strtolower($s['size'])] = ['name' => $i['name'], 'size' => $s['size'], 'price' => (float) $s['price'], 'sku' => $i['sku'], 'groups' => $i['groups'], 'category' => $c['name'], 'sold_out' => ! empty($i['sold_out'])];
                }
            }
        }
        $lines = [];
        $sub = 0.0;
        $raw = array_values((array) ($in['lines'] ?? []));
        (count($raw) >= 1 && count($raw) <= 40) || $this->fail('lines', 'Add something to your order first.');
        foreach ($raw as $l) {
            $key = mb_strtolower((string) ($l['sku'] ?? '')).'|'.mb_strtolower((string) ($l['size'] ?? ''));
            $f = $flat[$key] ?? $this->fail('lines', 'One of the items is not available any more. Please check your basket.');
            $f['sold_out'] && $this->fail('lines', $f['name'].' is sold out right now. Please remove it from your basket.');
            $qty = (int) ($l['qty'] ?? 0);
            ($qty >= 1 && $qty <= 50) || $this->fail('lines', 'Quantities must be between 1 and 50.');
            $mods = $this->choices($f['groups'], (array) ($l['mods'] ?? []), $f['name']);
            $each = $f['price'] + array_sum(array_column($mods, 'price'));
            $lines[] = ['category' => $f['category'], 'sku' => $f['sku'], 'name' => $f['name'], 'size' => $f['size'], 'qty' => $qty, 'unit' => $f['price'], 'mods' => $mods, 'total' => round($each * $qty, 2), 'note' => Str::limit(trim((string) ($l['note'] ?? '')), 120, '')];
            $sub += $each * $qty;
        }
        $sub = round($sub, 2);
        $min = (float) $r['min_order'];
        $sub >= $min || $this->fail('lines', 'The minimum order is '.number_format($min, 2).'.');
        $fee = 0.0;
        $zone = null;
        if ($mode === 'delivery') {
            $lat = isset($in['lat']) && $in['lat'] !== '' ? (float) $in['lat'] : null;
            $lng = isset($in['lng']) && $in['lng'] !== '' ? (float) $in['lng'] : null;
            $zone = $this->zoneFor($w->site, $lat, $lng, (string) ($in['district'] ?? ''));
            $zone || $this->fail('address', $this->zones($w->site)->isEmpty() ? 'This outlet has no delivery zones set up yet.' : 'Sorry, that place is outside our delivery area. Pin the delivery point on the map, or choose collection.');
            $zmin = ($zone->data['min_order'] ?? '') !== '' ? (float) $zone->data['min_order'] : 0.0;
            $sub >= $zmin || $this->fail('lines', 'For '.$zone->name.' the minimum order is '.number_format($zmin, 2).'.');
            $fee = round($this->feeFor($zone, $sub, now($w->site->timezone ?: 'UTC')), 2);
        }

        $loy = $this->loyalty($w, $mode, $lines, $sub, $member, (int) ($in['redeem_points'] ?? 0));

        return ['mode' => $mode, 'lines' => $lines, 'subtotal' => $sub, 'fee' => $fee, 'discount' => $loy['discount'], 'surcharge' => $loy['surcharge'], 'total' => round($sub + $fee - $loy['discount'] + $loy['surcharge'], 2), 'zone' => $zone?->code, 'zone_name' => $zone?->name, 'min_order' => $min,
            'loyalty' => $loy];
    }

    /**
     * What the loyalty programmes do to this basket, from the same engines the tills use. Combos need no guest. Campaign offers, points and the
     * wallet of a guest apply only to a member who proved who they are with an emailed code; a typed-in phone number never unlocks anyone's rewards.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function loyalty(Website $w, string $mode, array $lines, float $sub, ?\App\Models\Customer $member, int $redeem): array
    {
        $none = ['surcharge' => 0.0, 'discount' => 0.0, 'combos' => [], 'offers' => [], 'gifts' => [], 'messages' => [], 'bonus_points' => 0, 'redeem' => ['points' => 0, 'value' => 0.0], 'member' => null, 'label' => '', 'applied' => []];
        try {
            $site = $w->site;
            $type = ['delivery' => 'delivery', 'pickup' => 'take_out', 'dine_in' => 'dine_in'][$mode] ?? $mode;
            $eng = array_map(fn ($l, $i) => ['id' => $i, 'sku' => strtoupper($l['sku']), 'category' => $l['category'] ?? null, 'qty' => $l['qty'], 'unit_price_cents' => (int) round(($l['unit'] + array_sum(array_column($l['mods'], 'price'))) * 100)], $lines, array_keys($lines));
            $cm = app(\App\Services\ComboEngine::class)->assemble($site, $type, $eng, null, $member === null);
            $res = ['offers' => [], 'discount_cents' => 0, 'surcharge_cents' => 0, 'bonus_points' => 0, 'gifts' => [], 'messages' => []];
            $acct = $member ? \App\Models\LoyaltyAccount::where('customer_id', $member->id)->first() : null;
            $active = $acct && $acct->status === 'active';
            if ($member && $active) {
                $res = app(\App\Services\LoyaltyCampaigns::class)->evaluate($site, $member, ['order_type' => $type, 'total_cents' => max(0, (int) round($sub * 100) - $cm['saving_cents']), 'lines' => array_map(fn ($l, $i) => ['id' => $i, 'sku' => strtoupper($l['sku']), 'category' => $l['category'] ?? null, 'qty' => $l['qty'], 'unit_price_cents' => (int) round($l['unit'] * 100), 'mod_cents' => (int) round(array_sum(array_column($l['mods'], 'price')) * 100)], $lines, array_keys($lines))]);
            }
            $promo = min((int) round($sub * 100), (int) $cm['saving_cents'] + (int) $res['discount_cents']);
            $info = null;
            $redeemCents = 0;
            $points = 0;
            if ($member && $active) {
                $loy = app(\App\Services\LoyaltyService::class);
                $rule = $loy->ruleOn(now()->toDateString());
                $bal = $loy->balance($acct);
                $per = (int) ($rule?->redeem_value_cents ?? 0);
                $room = max(0, (int) round($sub * 100) - $promo);
                $max = $per > 0 ? min($bal, intdiv($room, $per)) : 0;
                $max >= (int) ($rule?->min_redeem_points ?? 0) || $max = 0;
                if ($redeem > 0) {
                    ($per > 0 && $redeem <= $max) || $this->fail('redeem_points', $max > 0 ? 'You can use up to '.$max.' points on this order.' : 'You cannot use points on this order.');
                    $points = $redeem;
                    $redeemCents = $points * $per;
                }
                $info = ['name' => explode(' ', trim($member->display_name))[0] ?? '', 'points' => $bal, 'tier' => $loy->tierFor($acct->id)['name'] ?? null, 'point_value' => $per / 100, 'max_points' => $max, 'min_points' => (int) ($rule?->min_redeem_points ?? 0)];
            }
            $discount = ($promo + $redeemCents) / 100;
            $names = array_merge(array_map(fn ($c) => (string) ($c['name'] ?? 'Combo'), (array) $cm['combos']), array_map(fn ($o) => (string) $o['name'], array_filter($res['offers'], fn ($o) => $o['discount_cents'] > 0)), $points ? [$points.' points'] : []);
            $applied = array_map(fn ($o) => ['campaign_id' => (int) $o['campaign_id'], 'version' => (int) $o['version'], 'name' => (string) $o['name'], 'discount_cents' => (int) $o['discount_cents'], 'bonus_points' => (int) $o['bonus_points'], 'surcharge_cents' => (int) ($o['surcharge_cents'] ?? 0)], $res['offers']);

            return ['surcharge' => round(((int) ($res['surcharge_cents'] ?? 0)) / 100, 2), 'discount' => round($discount, 2), 'combos' => array_map(fn ($c) => (array) $c, (array) $cm['combos']), 'offers' => array_map(fn ($o) => ['name' => $o['name'], 'discount' => $o['discount_cents'] / 100, 'bonus_points' => $o['bonus_points']], $res['offers']),
                'gifts' => $res['gifts'], 'messages' => $res['messages'], 'bonus_points' => (int) $res['bonus_points'], 'redeem' => ['points' => $points, 'value' => $redeemCents / 100], 'member' => $info,
                'label' => $names ? mb_substr('Loyalty: '.implode(', ', $names), 0, 120) : '', 'applied' => $applied];
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);   // loyalty never stops a guest from ordering: the order is simply taken at menu prices

            return $none;
        }
    }

    /** The rewards member who owns this phone number, so every order they place earns points; null when nobody does. */
    private function guestByPhone(string $phone): ?\App\Models\Customer
    {
        if (trim($phone) === '') {
            return null;
        }
        try {
            $c = app(\App\Services\CustomerService::class)->findByPhone($phone);

            return $c && \App\Models\LoyaltyAccount::where('customer_id', $c->id)->where('status', 'active')->exists() ? $c : null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Take the order. Cash and pay-at-counter orders go straight to the till; online payments wait until the money is confirmed.
     *
     * @return array{order: OnlineOrder, pay: ?array<string, mixed>}
     */
    public function place(Website $w, array $in, ?\App\Models\Customer $member = null): array
    {
        if ($key = (string) ($in['idem'] ?? '')) {
            if ($old = OnlineOrder::where('idem', $key)->first()) {
                return ['order' => $old, 'pay' => null];   // a retry of the same checkout: never a second order
            }
        }
        $q = $this->quote($w, $in, $member);
        // delivery and collection always need a name and phone; a dine-in order asks only for the fields the venue switched on
        $asked = (array) ($w->user_fields ?? []);
        $required = $w->mode === 'dine_in' ? array_values(array_intersect(['name', 'phone'], $asked)) : ['name', 'phone'];
        $cust = [];
        foreach (['name' => 100, 'phone' => 30, 'email' => 120, 'notes' => 250] as $f => $max) {
            $cust[$f] = $w->mode === 'dine_in' && ! in_array($f, $asked, true) && ! ($f === 'name' && ! empty($in['general'])) ? '' : Str::limit(trim((string) data_get($in, 'customer.'.$f, '')), $max, '');
        }
        foreach ($required as $f) {
            $cust[$f] !== '' || $this->fail('customer.'.$f, 'Please fill in your '.($f === 'name' ? 'name' : 'phone number').'.');
        }
        if ($cust['email'] !== '' && ! filter_var($cust['email'], FILTER_VALIDATE_EMAIL)) {
            $this->fail('customer.email', 'That email address does not look right.');
        }
        if ($cust['phone'] !== '' && ! preg_match('/^[0-9+()\s-]{7,30}$/', $cust['phone'])) {
            $this->fail('customer.phone', 'That phone number does not look right.');
        }
        $method = (string) ($in['payment_method'] ?? 'cash');
        $allowed = array_values((array) ($w->payments ?: ['cash']));
        in_array($method, $allowed, true) || $this->fail('payment_method', 'Choose how you would like to pay.');
        $table = null;
        $address = null;
        $tab = false;
        if ($q['mode'] === 'dine_in' && ! empty($in['general'])) {
            // the general QR code: no table is known, so the guest says who they are and where they sit, and the till opens a tab
            $cust['name'] !== '' || $this->fail('customer.name', 'Please tell us your name, so we can find you.');
            $table = Str::limit(trim(preg_replace('/[^\p{L}\p{N} .#-]/u', '', (string) ($in['table'] ?? ''))), 20, '');
            $table !== '' || $this->fail('table', 'Please enter your table number.');
            $tab = true;
        } elseif ($q['mode'] === 'dine_in') {
            $label = trim((string) ($in['table'] ?? ''));
            $known = collect($this->tables($w->site))->flatMap(fn ($s) => $s['tables'])->first(fn ($t) => mb_strtolower($t) === mb_strtolower($label));
            $known || $this->fail('table', 'Scan the QR code on your table again, we could not find that table.');
            $table = $known;
        }
        if ($q['mode'] === 'delivery') {
            $street = Str::limit(trim((string) data_get($in, 'address.street', '')), 120, '');
            $street !== '' || $this->fail('address.street', 'Enter the delivery address.');
            $zone = $this->zones($w->site)->firstWhere('code', $q['zone']);
            $address = ['street' => $street, 'landmark' => Str::limit(trim((string) data_get($in, 'address.landmark', '')), 80, ''), 'lat' => $in['lat'] ?? null, 'lng' => $in['lng'] ?? null,
                'district' => trim(explode(',', (string) ($zone->data['areas'] ?? ''))[0])];   // the POS matches delivery zones by district, so the order carries the zone's own
        }
        $method === 'mpesa' && $cust['phone'] === '' && $this->fail('customer.phone', 'M-Pesa needs your phone number.');
        $method === 'mpesa' && ! app(MpesaService::class)->stkReady() && $this->fail('payment_method', 'M-Pesa is not available right now.');
        $method === 'card' && ! app(PesapalService::class)->ready() && $this->fail('payment_method', 'Card payment is not available right now.');

        // whoever owns the phone number given earns the points, even without signing in; using points and member offers still needs the emailed-code sign-in
        $guest = $member ?? $this->guestByPhone((string) $cust['phone']);
        $order = DB::transaction(function () use ($w, $q, $cust, $method, $table, $address, $in, $tab, $member, $guest) {
            $n = OnlineOrder::whereDate('created_at', now()->toDateString())->where('site_id', $w->site_id)->count() + 1;

            $order = OnlineOrder::create([
                'number' => 'W'.now()->format('ymd').'-'.str_pad((string) $n, 3, '0', STR_PAD_LEFT).strtoupper(Str::random(2)), 'token' => bin2hex(random_bytes(20)), 'website_id' => $w->id, 'site_id' => $w->site_id,
                'mode' => $q['mode'], 'status' => 'new', 'customer' => $cust, 'address' => $address, 'table_label' => $table, 'as_tab' => $tab, 'lines' => $q['lines'], 'notes' => $cust['notes'] ?: null,
                'subtotal_cents' => (int) round($q['subtotal'] * 100), 'fee_cents' => (int) round($q['fee'] * 100), 'total_cents' => (int) round($q['total'] * 100), 'zone_code' => $q['zone'],
                'payment_method' => $method, 'payment_status' => in_array($method, ['mpesa', 'card'], true) ? 'pending' : 'unpaid', 'idem' => ($in['idem'] ?? null) ?: null,
                'promised_at' => $q['mode'] === 'dine_in' ? null : now()->addMinutes((int) self::rules($w)['lead_minutes']),
                'customer_id' => $guest?->id, 'discount_cents' => (int) round($q['discount'] * 100),
                'loyalty' => $guest !== null || $q['loyalty']['combos'] || $q['loyalty']['applied'] ? ['guest' => $guest?->number, 'label' => $q['loyalty']['label'], 'applied' => $q['loyalty']['applied'], 'combos' => $q['loyalty']['combos'],
                    'gifts' => $q['loyalty']['gifts'], 'messages' => $q['loyalty']['messages'], 'bonus_points' => $q['loyalty']['bonus_points'], 'redeem_points' => $q['loyalty']['redeem']['points'], 'surcharge_cents' => (int) round($q['loyalty']['surcharge'] * 100)] : null,
            ]);
            // points are spent now, so the same points cannot pay for a second order; they come back if this one is cancelled
            if ($member && $q['loyalty']['redeem']['points'] > 0) {
                $acct = \App\Models\LoyaltyAccount::where('customer_id', $member->id)->firstOrFail();
                try {
                    app(\App\Services\LoyaltyService::class)->redeem($acct, $q['loyalty']['redeem']['points'], $order->number, 'web-'.$order->number, $w->site);
                } catch (ApiError $e) {
                    $this->fail('redeem_points', $e->getMessage());
                }
            }

            return $order;
        });

        if ($member && $cust['phone'] !== '') {   // a phone number given at checkout joins the guest's central record, so every outlet and the call centre see the same contact
            try {
                $norm = preg_replace('/\D+/', '', $cust['phone']);
                \App\Models\CustomerContact::where('customer_id', $member->id)->where('kind', 'phone')->where('normalized', $norm)->exists()
                    || \App\Models\CustomerContact::create(['customer_id' => $member->id, 'kind' => 'phone', 'value' => $cust['phone'], 'normalized' => $norm, 'is_primary' => false]);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return ['order' => $order, 'pay' => $this->startPayment($order, $w)];
    }

    private function startPayment(OnlineOrder $o, Website $w): ?array
    {
        try {
            if ($o->payment_method === 'mpesa') {
                $r = app(MpesaService::class)->stkPush((string) data_get($o->customer, 'phone'), $o->total_cents, $o->number, 'Order '.$o->number);
                $o->update(['payment_ext' => $r['checkout_request_id']]);

                return ['kind' => 'mpesa', 'message' => $r['message']];
            }
            if ($o->payment_method === 'card') {
                $r = app(PesapalService::class)->submit(['reference' => $o->number, 'amount_cents' => $o->total_cents, 'currency' => $w->site->currency ?: 'KES', 'description' => 'Order '.$o->number,
                    'callback_url' => route('web.order', [$w->slug, $o->token]), 'name' => (string) (data_get($o->customer, 'name') ?: 'Guest'), 'email' => (string) (data_get($o->customer, 'email') ?: 'guest@example.com'), 'phone' => data_get($o->customer, 'phone')]);
                $o->update(['payment_ext' => $r['tracking_id']]);

                return ['kind' => 'card', 'redirect' => $r['redirect_url']];
            }
        } catch (ApiError $e) {
            $o->update(['payment_status' => 'failed', 'status' => 'cancelled', 'payment_ref' => Str::limit($e->getMessage(), 80, '')]);
            $this->releaseLoyalty($o);

            return ['kind' => 'error', 'message' => $e->getMessage()];
        }

        return null;
    }

    /** Ask the payment provider where an online payment stands and record it. */
    public function refreshPayment(OnlineOrder $o): OnlineOrder
    {
        if ($o->payment_status !== 'pending' || ! $o->payment_ext) {
            return $o;
        }
        if ($o->payment_method === 'mpesa') {
            $t = app(MpesaService::class)->lookupStk($o->payment_ext);
            $ok = $t && $t['status'] !== 'failed' ? true : null;
            $ok === null && $t && $t['status'] === 'failed' && ($ok = false);
            if ($ok === null && ($q = app(MpesaService::class)->stkQuery($o->payment_ext))) {
                $ok = $q['ok'];
            }
            if ($ok === true && $t && $t['amount_cents'] >= $o->total_cents - 100) {
                $o->update(['payment_status' => 'paid', 'payment_ref' => (string) ($t['trans_id'] ?? '')]);
            } elseif ($ok === true && ! $t) {
                $o->update(['payment_status' => 'paid', 'payment_ref' => 'stk']);
            } elseif ($ok === false) {
                $o->update(['payment_status' => 'failed', 'status' => 'cancelled', 'payment_ref' => 'M-Pesa payment not completed']);
                $this->releaseLoyalty($o);
            }
        } elseif ($o->payment_method === 'card' && ($s = app(PesapalService::class)->status($o->payment_ext))) {
            if ($s['state'] === 'paid' && $s['amount_cents'] >= $o->total_cents - 1 && $s['merchant_reference'] === $o->number) {   // our own reference and amount, never the redirect's word for it
                $o->update(['payment_status' => 'paid', 'payment_ref' => $s['reference']]);
            } elseif ($s['state'] === 'failed') {
                $o->update(['payment_status' => 'failed', 'status' => 'cancelled', 'payment_ref' => 'Card payment failed']);
                $this->releaseLoyalty($o);
            }
        }

        return $o->refresh();
    }

    // ------------------------------------------------------------------ the till

    /** Orders the till should take now: not yet pulled, and either payable at the till or already paid online. @return list<array<string, mixed>> */
    public function forPos(Site $site): array
    {
        return OnlineOrder::where('site_id', $site->id)->whereNull('pos_pulled_at')->where('status', 'new')->whereIn('payment_status', ['unpaid', 'paid'])->orderBy('id')->limit(30)->get()
            ->map(fn (OnlineOrder $o) => ['ref' => $o->number, 'mode' => $o->mode, 'as_tab' => (bool) $o->as_tab, 'customer' => $o->customer, 'address' => $o->address, 'table' => $o->table_label, 'lines' => $o->lines, 'notes' => $o->notes,
                'fee_cents' => $o->fee_cents, 'discount_cents' => (int) $o->discount_cents, 'loyalty' => $o->loyalty, 'total_cents' => $o->total_cents, 'zone' => $o->zone_code, 'promised_at' => $o->promised_at?->toIso8601String(),
                'payment' => ['method' => $o->payment_method, 'status' => $o->payment_status, 'ref' => $o->payment_ref],
                'settle' => (bool) self::rules($o->website)['auto_settle'], 'etims' => (bool) self::rules($o->website)['etims']])->all();
    }

    /** The till took these orders. */
    public function ack(Site $site, array $refs): int
    {
        return OnlineOrder::where('site_id', $site->id)->whereIn('number', $refs)->whereNull('pos_pulled_at')->update(['pos_pulled_at' => now(), 'status' => 'accepted', 'pos_state' => 'received']);
    }

    /** @return array{name: string, email: ?string, points: int, tier: ?string} what the guest may see about themselves on the website */
    public function memberInfo(?\App\Models\Customer $c): array
    {
        $acct = $c ? \App\Models\LoyaltyAccount::where('customer_id', $c->id)->first() : null;
        $loy = app(\App\Services\LoyaltyService::class);

        return ['name' => $c ? (explode(' ', trim($c->display_name))[0] ?? '') : '', 'full_name' => $c?->display_name, 'points' => $acct ? $loy->balance($acct) : 0, 'tier' => $acct ? ($loy->tierFor($acct->id)['name'] ?? null) : null];
    }

    /** The order will never be served: points the guest spent on it go back to them, once. */
    public function releaseLoyalty(OnlineOrder $o): void
    {
        $l = (array) $o->loyalty;
        if (($l['redeem_points'] ?? 0) > 0 && empty($l['redeem_returned'])) {
            try {
                app(\App\Services\LoyaltyService::class)->reverseRedeemByKey($o->site, 'web-'.$o->number, 'Online order '.$o->number.' was cancelled');
                $o->update(['loyalty' => $l + ['redeem_returned' => true]]);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** States the till reports: ref => accepted|preparing|ready|out|completed|cancelled. */
    public function states(Site $site, array $states): int
    {
        $n = 0;
        foreach ($states as $ref => $state) {
            if (! in_array($state, ['accepted', 'preparing', 'ready', 'out', 'completed', 'cancelled'], true)) {
                continue;
            }
            $hit = OnlineOrder::where('site_id', $site->id)->where('number', (string) $ref)->whereNotNull('pos_pulled_at')->whereNotIn('status', ['completed', 'cancelled'])->first();
            if ($hit) {
                $hit->update(['status' => $state, 'pos_state' => $state]);
                $state === 'cancelled' && $this->releaseLoyalty($hit);
                $n++;
            }
        }

        return $n;
    }
}
