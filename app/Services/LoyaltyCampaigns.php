<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyCampaign;
use App\Models\LoyaltyLedger;
use App\Models\Sale;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The campaign engine. A campaign is "when these conditions hold, do these actions", saved as versions that never change, so an order is always
 * judged by the version it was quoted on. Quoting has no side effects. Committing (when the sale closes) is idempotent per order and campaign.
 *
 * Conditions: order_amount, order_type, happy_hour, tier, birthday, orders_in_period, first_order, points_balance, item_in_order, category_in_order.
 * Actions:    discount_percent, discount_amount, bonus_points, bonus_points_percent, gift, message.
 * Amounts in a definition are minor units (cents).
 */
class LoyaltyCampaigns
{
    public const CONDITIONS = ['order_amount' => 'Order amount', 'order_type' => 'Order type', 'happy_hour' => 'Happy hour', 'tier' => 'Guest tier', 'birthday' => 'Around the guest\'s birthday',
        'orders_in_period' => 'Number of orders in a period', 'first_order' => 'First order', 'points_balance' => 'Points balance', 'item_in_order' => 'Item in the order', 'category_in_order' => 'Menu category in the order',
        'guest_in_category' => 'Guest belongs to category', 'guest_not_in_category' => 'Guest does not belong to category',
        'schedule' => 'Schedule (weekdays, day of the month or yearly date)', 'last_visit' => 'Days since the last visit', 'days_after_first' => 'Days since the first visit or sign-up', 'place_of_sale' => 'Outlet (place of sale)',
        'account_balance' => 'Wallet balance', 'items_over_period' => 'Items bought over a period (across orders)', 'campaign_activated' => 'Another campaign applied on this order', 'coupon' => 'Guest holds a valid coupon', 'gift_card_series' => 'Paid with a gift card of a series'];

    public const ACTIONS = ['discount_percent' => 'Discount % on the order', 'discount_amount' => 'Discount amount on the order', 'bonus_points' => 'Bonus points', 'bonus_points_percent' => 'Bonus points as % of the order',
        'gift' => 'Gift for the guest', 'message' => 'Message for the cashier and receipt', 'prompt' => 'Prompt for the cashier (suggest an item or offer)',
        'assign_category' => 'Assign guest to a category', 'exclude_category' => 'Remove guest from a category', 'topup_account' => 'Top up a wallet', 'send_message' => 'Send the guest a message',
        'item_discount' => 'Discount on chosen items or categories', 'surcharge_amount' => 'Surcharge amount on the order', 'surcharge_percent' => 'Surcharge % on the order', 'custom_discount' => 'Let the cashier enter a custom discount (with a reason)',
        'auto_topup' => 'Top up wallets on a schedule (no order needed)', 'zero_out_points' => 'Zero out points on a schedule (no order needed)'];

    private const OPS = ['>=', '>', '<=', '<', '=='];

    // ------------------------------------------------------------ authoring

    /** @param array<string, mixed> $in @return array<string, mixed> a clean definition, or an ApiError */
    public function cleanDefinition(array $in): array
    {
        $conds = [];
        foreach ((array) ($in['conditions'] ?? []) as $c) {
            $t = (string) ($c['type'] ?? '');
            isset(self::CONDITIONS[$t]) || throw new ApiError("Unknown condition \"$t\".", 'VALIDATION_FAILED', 422);
            $op = in_array($c['op'] ?? '>=', self::OPS, true) ? ($c['op'] ?? '>=') : '>=';
            $conds[] = match ($t) {
                'order_amount', 'points_balance' => ['type' => $t, 'op' => $op, 'value' => max(0, (int) ($c['value'] ?? 0))],
                'orders_in_period' => ['type' => $t, 'op' => $op, 'value' => max(0, (int) ($c['value'] ?? 0)), 'days' => max(1, min(3650, (int) ($c['days'] ?? 30)))],
                'order_type', 'tier' => ['type' => $t, 'in' => array_values(array_filter(array_map(fn ($x) => trim((string) $x), (array) ($c['in'] ?? [])))) ?: throw new ApiError('Choose at least one value for '.self::CONDITIONS[$t].'.', 'VALIDATION_FAILED', 422)],
                'happy_hour' => ['type' => $t, 'days' => array_values(array_filter(array_map('intval', (array) ($c['days'] ?? [1, 2, 3, 4, 5, 6, 7])), fn ($d) => $d >= 1 && $d <= 7)) ?: [1, 2, 3, 4, 5, 6, 7],
                    'from' => preg_match('/^\d{2}:\d{2}$/', (string) ($c['from'] ?? '')) ? $c['from'] : '00:00', 'to' => preg_match('/^\d{2}:\d{2}$/', (string) ($c['to'] ?? '')) ? $c['to'] : '23:59'],
                'birthday' => ['type' => $t, 'days' => max(0, min(60, (int) ($c['days'] ?? 7)))],
                'first_order' => ['type' => $t],
                'schedule' => ['type' => $t, 'days' => array_values(array_filter(array_map('intval', (array) ($c['days'] ?? [1, 2, 3, 4, 5, 6, 7])), fn ($d) => $d >= 1 && $d <= 7)) ?: [1, 2, 3, 4, 5, 6, 7],
                    'month_day' => ! empty($c['month_day']) ? max(1, min(31, (int) $c['month_day'])) : null, 'yearly' => preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', (string) ($c['yearly'] ?? '')) ? $c['yearly'] : null],
                'last_visit', 'days_after_first' => ['type' => $t, 'op' => $op, 'value' => max(0, (int) ($c['value'] ?? 0))],
                'place_of_sale' => ['type' => $t, 'codes' => array_values(array_filter(array_map(fn ($x) => strtoupper(trim((string) $x)), (array) ($c['codes'] ?? [])))) ?: throw new ApiError('List at least one outlet code.', 'VALIDATION_FAILED', 422)],
                'account_balance' => ['type' => $t, 'program' => strtoupper(trim((string) ($c['program'] ?? ''))) ?: throw new ApiError('Give the wallet program code.', 'VALIDATION_FAILED', 422), 'op' => $op, 'value' => max(0, (int) ($c['value'] ?? 0))],
                'items_over_period' => ['type' => $t, 'skus' => array_values(array_filter(array_map(fn ($x) => strtoupper(trim((string) $x)), (array) ($c['skus'] ?? [])))), 'categories' => array_values(array_filter(array_map(fn ($x) => trim((string) $x), (array) ($c['categories'] ?? [])))),
                    'op' => $op, 'value' => max(0, (int) ($c['value'] ?? 0)), 'days' => max(1, min(3650, (int) ($c['days'] ?? 30)))],
                'coupon' => ['type' => $t, 'codes' => array_values(array_filter(array_map(fn ($x) => strtoupper(trim((string) $x)), (array) ($c['codes'] ?? [])))) ?: throw new ApiError('List the coupon tags (the campaign name written on the vouchers).', 'VALIDATION_FAILED', 422)],
                'gift_card_series' => ['type' => $t, 'codes' => array_values(array_filter(array_map(fn ($x) => strtoupper(trim((string) $x)), (array) ($c['codes'] ?? [])))) ?: throw new ApiError('List at least one gift card series.', 'VALIDATION_FAILED', 422)],
                'campaign_activated' => ['type' => $t, 'codes' => array_values(array_filter(array_map(fn ($x) => strtoupper(trim((string) $x)), (array) ($c['codes'] ?? [])))) ?: throw new ApiError('List at least one campaign code.', 'VALIDATION_FAILED', 422)],
                'guest_in_category', 'guest_not_in_category' => ['type' => $t, 'codes' => array_values(array_filter(array_map(fn ($x) => strtoupper(trim((string) $x)), (array) ($c['codes'] ?? [])))) ?: throw new ApiError('List at least one category code.', 'VALIDATION_FAILED', 422)],
                'item_in_order' => ['type' => $t, 'skus' => array_values(array_filter(array_map(fn ($x) => strtoupper(trim((string) $x)), (array) ($c['skus'] ?? [])))) ?: throw new ApiError('List at least one item code.', 'VALIDATION_FAILED', 422), 'min_qty' => max(1, (int) ($c['min_qty'] ?? 1))],
                'category_in_order' => ['type' => $t, 'categories' => array_values(array_filter(array_map(fn ($x) => trim((string) $x), (array) ($c['categories'] ?? [])))) ?: throw new ApiError('List at least one category.', 'VALIDATION_FAILED', 422), 'min_qty' => max(1, (int) ($c['min_qty'] ?? 1))],
            };
        }
        $acts = [];
        foreach ((array) ($in['actions'] ?? []) as $a) {
            $t = (string) ($a['type'] ?? '');
            isset(self::ACTIONS[$t]) || throw new ApiError("Unknown action \"$t\".", 'VALIDATION_FAILED', 422);
            $acts[] = match ($t) {
                'discount_percent' => ['type' => $t, 'value' => ($v = (float) ($a['value'] ?? 0)) > 0 && $v <= 100 ? $v : throw new ApiError('A percentage discount is above 0 and at most 100.', 'VALIDATION_FAILED', 422), 'max_cents' => isset($a['max_cents']) && $a['max_cents'] !== '' ? max(0, (int) $a['max_cents']) : null],
                'item_discount' => ['type' => $t, 'skus' => array_values(array_filter(array_map(fn ($x) => strtoupper(trim((string) $x)), (array) ($a['skus'] ?? [])))), 'categories' => array_values(array_filter(array_map(fn ($x) => trim((string) $x), (array) ($a['categories'] ?? [])))),
                    'percent' => ($p = (float) ($a['percent'] ?? 0)) >= 0 && $p <= 100 ? $p : throw new ApiError('Percent must be 0 to 100.', 'VALIDATION_FAILED', 422), 'amount' => max(0, (int) ($a['amount'] ?? 0)), 'include_modifiers' => ! empty($a['include_modifiers'])]
                    + ((empty($a['skus']) && empty($a['categories'])) ? throw new ApiError('Name the items or categories.', 'VALIDATION_FAILED', 422) : (((float) ($a['percent'] ?? 0)) > 0 || (int) ($a['amount'] ?? 0) > 0 ? [] : throw new ApiError('Give a percent or an amount per item.', 'VALIDATION_FAILED', 422))),
                'surcharge_amount' => ['type' => $t, 'value' => ($v = (int) ($a['value'] ?? 0)) > 0 ? $v : throw new ApiError('A surcharge amount must be above zero.', 'VALIDATION_FAILED', 422)],
                'surcharge_percent' => ['type' => $t, 'value' => ($v = (float) ($a['value'] ?? 0)) > 0 && $v <= 100 ? $v : throw new ApiError('A surcharge percent must be above 0 and at most 100.', 'VALIDATION_FAILED', 422), 'max_cents' => isset($a['max_cents']) && $a['max_cents'] !== '' ? max(0, (int) $a['max_cents']) : null],
                'custom_discount' => ['type' => $t, 'percent' => ($p = (float) ($a['percent'] ?? 0)) > 0 && $p <= 100 ? $p : throw new ApiError('Give the most the cashier may take off, as a percent (1 to 100).', 'VALIDATION_FAILED', 422)],
                'auto_topup' => ['type' => $t, 'program' => strtoupper(trim((string) ($a['program'] ?? ''))) ?: throw new ApiError('Give the wallet program code.', 'VALIDATION_FAILED', 422), 'amount' => ($v = (int) ($a['amount'] ?? 0)) > 0 ? $v : throw new ApiError('The top-up amount must be above zero.', 'VALIDATION_FAILED', 422),
                    'every' => in_array($a['every'] ?? 'month', ['day', 'week', 'month'], true) ? ($a['every'] ?? 'month') : 'month', 'on' => max(1, min(31, (int) ($a['on'] ?? 1))), 'at' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($a['at'] ?? '')) ? $a['at'] : '06:00', 'retry_hours' => max(1, min(72, (int) ($a['retry_hours'] ?? 6)))],
                'zero_out_points' => ['type' => $t, 'every' => in_array($a['every'] ?? 'month', ['day', 'week', 'month', 'year'], true) ? ($a['every'] ?? 'month') : 'month', 'on' => max(1, min(31, (int) ($a['on'] ?? 1))), 'at' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($a['at'] ?? '')) ? $a['at'] : '03:00'],
                'discount_amount' => ['type' => $t, 'value' => ($v = (int) ($a['value'] ?? 0)) > 0 ? $v : throw new ApiError('A discount amount must be above zero.', 'VALIDATION_FAILED', 422)],
                'bonus_points' => ['type' => $t, 'points' => ($v = (int) ($a['points'] ?? 0)) > 0 && $v <= 100000 ? $v : throw new ApiError('Bonus points: a whole number up to 100000.', 'VALIDATION_FAILED', 422)],
                'bonus_points_percent' => ['type' => $t, 'percent' => ($v = (float) ($a['percent'] ?? 0)) > 0 && $v <= 100 ? $v : throw new ApiError('Bonus points %: above 0 and at most 100.', 'VALIDATION_FAILED', 422)],
                'gift' => ['type' => $t, 'text' => mb_substr(trim((string) ($a['text'] ?? '')) ?: throw new ApiError('Say what the gift is.', 'VALIDATION_FAILED', 422), 0, 120), 'sku' => ($s = strtoupper(trim((string) ($a['sku'] ?? '')))) !== '' ? $s : null],
                'message', 'prompt' => ['type' => $t, 'text' => mb_substr(trim((string) ($a['text'] ?? '')) ?: throw new ApiError('Write the message.', 'VALIDATION_FAILED', 422), 0, 160)],
                'assign_category' => ['type' => $t, 'code' => strtoupper(trim((string) ($a['code'] ?? ''))) ?: throw new ApiError('Give the category code.', 'VALIDATION_FAILED', 422), 'days' => ! empty($a['days']) ? max(1, min(3650, (int) $a['days'])) : null],
                'exclude_category' => ['type' => $t, 'code' => strtoupper(trim((string) ($a['code'] ?? ''))) ?: throw new ApiError('Give the category code.', 'VALIDATION_FAILED', 422), 'then' => ($x = strtoupper(trim((string) ($a['then'] ?? '')))) !== '' ? $x : null],
                'topup_account' => ['type' => $t, 'program' => strtoupper(trim((string) ($a['program'] ?? ''))) ?: throw new ApiError('Give the wallet program code.', 'VALIDATION_FAILED', 422), 'amount' => ($v = (int) ($a['amount'] ?? 0)) > 0 ? $v : throw new ApiError('The top-up amount must be above zero.', 'VALIDATION_FAILED', 422)],
                'send_message' => ['type' => $t, 'channel' => in_array($a['channel'] ?? '', ['sms', 'whatsapp', 'push', 'webhook'], true) ? $a['channel'] : throw new ApiError('Choose SMS, WhatsApp, push or webhook.', 'VALIDATION_FAILED', 422),
                    'text' => mb_substr(trim((string) ($a['text'] ?? '')) ?: throw new ApiError('Write the message. You may use {name}, {points} and {site}.', 'VALIDATION_FAILED', 422), 0, 300)],
            };
        }
        $acts !== [] || throw new ApiError('A campaign needs at least one action.', 'VALIDATION_FAILED', 422);

        return ['mode' => ($in['mode'] ?? 'all') === 'any' ? 'any' : 'all', 'conditions' => $conds, 'actions' => $acts];
    }

    /** @param array<string, mixed> $in code, name, description, priority, stack_group, exclusive, starts_on, ends_on, site_ids, definition */
    public function save(User $by, ?LoyaltyCampaign $c, array $in): LoyaltyCampaign
    {
        $by->allows('loyalty.manage') || throw new ApiError('You may not change loyalty campaigns.', 'FORBIDDEN', 403);
        $def = $this->cleanDefinition($in['definition'] ?? []);
        $code = $c?->code ?? (strtoupper(trim((string) ($in['code'] ?? ''))) ?: throw new ApiError('Give the campaign a code.', 'VALIDATION_FAILED', 422));   // a campaign keeps its code
        preg_match('/^[A-Z0-9_-]{1,30}$/', $code) || throw new ApiError('A code uses letters, digits, dash and underscore.', 'VALIDATION_FAILED', 422);
        LoyaltyCampaign::where('code', $code)->when($c, fn ($q) => $q->where('id', '!=', $c->id))->exists() && throw new ApiError('That code is already used.', 'DUPLICATE', 409);
        $f = ['code' => $code, 'name' => mb_substr(trim((string) $in['name']), 0, 100), 'description' => isset($in['description']) ? mb_substr((string) $in['description'], 0, 400) : null, 'priority' => (int) ($in['priority'] ?? 100),
            'stack_group' => ($g = trim((string) ($in['stack_group'] ?? ''))) !== '' ? mb_substr($g, 0, 30) : null, 'exclusive' => (bool) ($in['exclusive'] ?? false), 'starts_on' => ($in['starts_on'] ?? null) ?: null, 'ends_on' => ($in['ends_on'] ?? null) ?: null,
            'site_ids' => ! empty($in['site_ids']) ? array_values(array_map('intval', (array) $in['site_ids'])) : null, 'chain_id' => ! empty($in['chain_id']) ? (int) $in['chain_id'] : null, 'updated_by' => $by->id];
        $f['ends_on'] && $f['starts_on'] && $f['ends_on'] < $f['starts_on'] && throw new ApiError('The end date is before the start date.', 'VALIDATION_FAILED', 422);

        return DB::transaction(function () use ($by, $c, $f, $def) {
            if ($c) {
                $before = $c->definition;
                $c->fill($f);
                if ($before !== $def || $c->isDirty('name')) {
                    $c->version = (int) $c->version + 1;
                }
                $c->definition = $def;
                $c->save();
            } else {
                $c = LoyaltyCampaign::create($f + ['definition' => $def, 'status' => 'draft', 'version' => 1, 'created_by' => $by->id]);
            }
            DB::table('loyalty_campaign_versions')->updateOrInsert(['campaign_id' => $c->id, 'version' => $c->version], ['name' => $c->name, 'definition' => json_encode($c->definition), 'created_by' => $by->id, 'created_at' => now()]);
            Audit::record('loyalty.campaign.save', 'loyalty_campaign', $c->id, null, ['code' => $c->code, 'version' => $c->version, 'status' => $c->status], null, null, $by->id);

            return $c;
        });
    }

    public function setStatus(User $by, LoyaltyCampaign $c, string $to): LoyaltyCampaign
    {
        $by->allows('loyalty.manage') || throw new ApiError('You may not change loyalty campaigns.', 'FORBIDDEN', 403);
        in_array($to, ['active', 'paused', 'archived', 'draft'], true) || throw new ApiError('Unknown status.', 'VALIDATION_FAILED', 422);
        if ($to === 'active') {
            $this->cleanDefinition($c->definition);   // never switch on something that no longer validates
        }
        $from = $c->status;
        $c->update(['status' => $to, 'updated_by' => $by->id]);
        Audit::record('loyalty.campaign.status', 'loyalty_campaign', $c->id, ['status' => $from], ['status' => $to], null, null, $by->id);
        $to === 'active' && app(LoyaltyEvents::class)->emit('campaign.activated', ['campaign' => $c->code, 'name' => $c->name], 'campact:'.$c->id.':'.$c->version.':'.now()->format('YmdHi'));

        return $c;
    }

    // ------------------------------------------------------------ evaluation

    /** @return \Illuminate\Support\Collection<int, LoyaltyCampaign> */
    public function activeFor(Site $site, Carbon $at): \Illuminate\Support\Collection
    {
        $d = $at->copy()->setTimezone($site->timezone ?: 'UTC')->toDateString();

        return LoyaltyCampaign::where('status', 'active')->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $d))->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $d))
            ->orderBy('priority')->orderBy('id')->get()->filter(fn ($c) => $c->site_ids ? in_array($site->id, $c->site_ids, true) : (! $c->chain_id || (int) $c->chain_id === (int) $site->chain_id))->values();
    }

    /**
     * What this order earns. No side effects. $order: order_type, total_cents, lines[{sku,category,qty}], at (optional).
     *
     * @param  array<string, mixed>  $order
     * @return array{offers: list<array<string, mixed>>, discount_cents: int, bonus_points: int, gifts: list<string>, messages: list<string>, trace: list<array<string, mixed>>}
     */
    public function evaluate(Site $site, ?Customer $customer, array $order, ?array $definitions = null): array
    {
        $at = isset($order['at']) ? Carbon::parse($order['at']) : now();
        $local = $at->copy()->setTimezone($site->timezone ?: 'UTC');
        $ctx = $this->context($customer, $local) + ['site' => $site, 'applied' => []];
        $total = max(0, (int) ($order['total_cents'] ?? 0));
        $left = $total;
        $offers = $trace = $gifts = $msgs = [];
        $groups = [];
        $dTotal = $bTotal = $sTotal = 0;
        $custom = 0.0;
        $list = $definitions !== null ? collect($definitions) : $this->activeFor($site, $at)->map(fn ($c) => ['id' => $c->id, 'code' => $c->code, 'name' => $c->name, 'version' => $c->version, 'stack_group' => $c->stack_group, 'exclusive' => $c->exclusive, 'definition' => $c->definition]);
        foreach ($list as $c) {
            if ($c['stack_group'] && isset($groups[$c['stack_group']])) {
                $trace[] = ['campaign' => $c['code'], 'applied' => false, 'why' => 'Another campaign in the group "'.$c['stack_group'].'" already applied.'];
                continue;
            }
            [$ok, $why] = $this->passes($c['definition'], $ctx, $order, $total);
            if (! $ok) {
                $trace[] = ['campaign' => $c['code'], 'applied' => false, 'why' => $why];
                continue;
            }
            $disc = $bonus = $sur = 0;
            $g = $m = $fx = [];
            foreach ($c['definition']['actions'] as $a) {
                switch ($a['type']) {
                    case 'discount_percent':
                        $x = (int) floor($left * $a['value'] / 100);
                        $a['max_cents'] !== null && $x = min($x, (int) $a['max_cents']);
                        $x = min($x, $left - $disc);
                        $disc += max(0, $x);
                        break;
                    case 'discount_amount':
                        $disc += max(0, min((int) $a['value'], $left - $disc));
                        break;
                    case 'item_discount':
                        $x = 0;
                        foreach ((array) ($order['lines'] ?? []) as $ln) {
                            $hit = in_array(strtoupper((string) ($ln['sku'] ?? '')), $a['skus'], true) || in_array(mb_strtolower((string) ($ln['category'] ?? '')), array_map('mb_strtolower', $a['categories']), true);
                            if (! $hit) {
                                continue;
                            }
                            $unit = (int) ($ln['unit_price_cents'] ?? 0) + ($a['include_modifiers'] ? (int) ($ln['mod_cents'] ?? 0) : 0);
                            $each = $a['percent'] > 0 ? (int) floor($unit * $a['percent'] / 100) : min($unit, (int) $a['amount']);
                            $x += $each * max(1, (int) ($ln['qty'] ?? 1));
                        }
                        $disc += max(0, min($x, $left - $disc));
                        break;
                    case 'surcharge_amount':
                        $sur += (int) $a['value'];
                        break;
                    case 'surcharge_percent':
                        $x = (int) floor(max(0, $left - $disc) * $a['value'] / 100);
                        $a['max_cents'] !== null && $x = min($x, (int) $a['max_cents']);
                        $sur += $x;
                        break;
                    case 'custom_discount':
                        $custom = max($custom, (float) $a['percent']);
                        break;
                    case 'auto_topup':
                    case 'zero_out_points':
                        break;   // run on their own schedule, never while quoting an order
                    case 'bonus_points':
                        $bonus += (int) $a['points'];
                        break;
                    case 'bonus_points_percent':
                        $bonus += (int) floor(max(0, $total - $disc) / 100 * $a['percent']);
                        break;
                    case 'gift':
                        $g[] = $a['text'];
                        break;
                    case 'message':
                        $m[] = $a['text'];
                        break;
                    case 'prompt':
                        $m[] = 'Suggest: '.$a['text'];
                        break;
                    case 'assign_category':
                    case 'exclude_category':
                    case 'topup_account':
                    case 'send_message':
                        $fx[] = $a;   // done when the sale closes, never while quoting
                        break;
                }
            }
            $left -= $disc;
            $dTotal += $disc;
            $bTotal += $bonus;
            $sTotal += $sur;
            $gifts = array_merge($gifts, $g);
            $msgs = array_merge($msgs, $m);
            $c['stack_group'] && $groups[$c['stack_group']] = true;
            $ctx['applied'][] = strtoupper((string) $c['code']);
            $offers[] = ['campaign_id' => $c['id'], 'code' => $c['code'], 'name' => $c['name'], 'version' => $c['version'], 'discount_cents' => $disc, 'surcharge_cents' => $sur, 'bonus_points' => $bonus, 'gifts' => $g, 'messages' => $m, 'effects' => $fx];
            $trace[] = ['campaign' => $c['code'], 'applied' => true, 'why' => 'All conditions met.'];
            if ($c['exclusive']) {
                break;
            }
        }

        return ['offers' => $offers, 'discount_cents' => $dTotal, 'surcharge_cents' => $sTotal, 'custom_discount_percent' => $custom, 'bonus_points' => $bTotal, 'gifts' => $gifts, 'messages' => $msgs, 'trace' => $trace];
    }

    /** @return array<string, mixed> */
    private function context(?Customer $c, Carbon $local): array
    {
        $acct = $c ? LoyaltyAccount::where('customer_id', $c->id)->first() : null;
        $loy = app(LoyaltyService::class);

        return ['customer' => $c, 'local' => $local, 'points' => $acct ? $loy->balance($acct) : 0, 'tier' => $acct ? ($loy->tierFor($acct->id)['name'] ?? null) : null, 'member' => (bool) $acct && $acct->status === 'active',
            'cats' => $c ? app(CustomerCategories::class)->codesFor($c->id) : []];
    }

    /** @return array{0: bool, 1: string} */
    private function passes(array $def, array $ctx, array $order, int $total): array
    {
        $needsGuest = ['tier', 'birthday', 'orders_in_period', 'first_order', 'points_balance', 'guest_in_category', 'guest_not_in_category', 'last_visit', 'days_after_first', 'account_balance', 'items_over_period', 'coupon'];
        $any = $def['mode'] === 'any';
        $firstWhy = '';
        if (! $def['conditions']) {
            return [true, ''];
        }
        foreach ($def['conditions'] as $c) {
            [$ok, $why] = in_array($c['type'], $needsGuest, true) && ! $ctx['member'] ? [false, 'The guest is not an active loyalty member.'] : $this->check($c, $ctx, $order, $total);
            if ($any && $ok) {
                return [true, ''];
            }
            if (! $any && ! $ok) {
                return [false, $why];
            }
            $firstWhy = $firstWhy ?: $why;
        }

        return $any ? [false, $firstWhy] : [true, ''];
    }

    private function cmp(int|float $a, string $op, int|float $b): bool
    {
        return match ($op) { '>=' => $a >= $b, '>' => $a > $b, '<=' => $a <= $b, '<' => $a < $b, default => $a == $b };
    }

    /** @return array{0: bool, 1: string} */
    private function check(array $c, array $ctx, array $order, int $total): array
    {
        $local = $ctx['local'];
        $lines = (array) ($order['lines'] ?? []);
        switch ($c['type']) {
            case 'order_amount':
                return [$this->cmp($total, $c['op'], $c['value']), 'Order amount '.$total.' is not '.$c['op'].' '.$c['value'].'.'];
            case 'order_type':
                $t = strtolower((string) ($order['order_type'] ?? ''));

                return [in_array($t, array_map('strtolower', $c['in']), true), 'Order type "'.$t.'" is not one of '.implode(', ', $c['in']).'.'];
            case 'happy_hour':
                $now = $local->format('H:i');

                return [in_array($local->dayOfWeekIso, $c['days'], true) && $now >= $c['from'] && $now <= $c['to'], 'It is '.$local->format('D H:i').', outside the happy hour.'];
            case 'tier':
                return [in_array(mb_strtolower((string) $ctx['tier']), array_map('mb_strtolower', $c['in']), true), 'The guest tier ('.($ctx['tier'] ?: 'none').') is not one of '.implode(', ', $c['in']).'.'];
            case 'birthday':
                $b = $ctx['customer']?->birthday;
                if (! $b) {
                    return [false, 'The guest has not given a birthday.'];
                }
                $next = Carbon::create($local->year, $b->month, $b->day, 0, 0, 0, $local->getTimezone());
                $diff = abs($local->copy()->startOfDay()->diffInDays($next, false));
                $diff = min($diff, abs($local->copy()->startOfDay()->diffInDays($next->copy()->addYear(), false)), abs($local->copy()->startOfDay()->diffInDays($next->copy()->subYear(), false)));

                return [$diff <= $c['days'], 'The birthday is '.$diff.' days away (limit '.$c['days'].').'];
            case 'orders_in_period':
                $n = Sale::where('customer_id', $ctx['customer']->id)->where('status', 'closed')->where('closed_at', '>=', $local->copy()->subDays($c['days'])->utc())->count();

                return [$this->cmp($n, $c['op'], $c['value']), "The guest has $n orders in ".$c['days'].' days.'];
            case 'first_order':
                return [! Sale::where('customer_id', $ctx['customer']->id)->where('status', 'closed')->exists(), 'The guest has ordered before.'];
            case 'points_balance':
                return [$this->cmp($ctx['points'], $c['op'], $c['value']), 'The balance is '.$ctx['points'].' points.'];
            case 'schedule':
                $ok = in_array($local->dayOfWeekIso, $c['days'], true) && ($c['month_day'] === null || $local->day === $c['month_day']) && ($c['yearly'] === null || $local->format('m-d') === $c['yearly']);

                return [$ok, 'Today ('.$local->format('D j M').') is not on the schedule.'];
            case 'last_visit':
                $last = Sale::where('customer_id', $ctx['customer']->id)->where('status', 'closed')->max('closed_at');
                if (! $last) {
                    return [false, 'The guest has no earlier visit.'];
                }
                $d = (int) Carbon::parse($last)->startOfDay()->diffInDays($local->copy()->startOfDay());

                return [$this->cmp($d, $c['op'], $c['value']), "The last visit was $d days ago."];
            case 'days_after_first':
                $first = Sale::where('customer_id', $ctx['customer']->id)->where('status', 'closed')->min('closed_at');
                $enrolled = LoyaltyAccount::where('customer_id', $ctx['customer']->id)->value('enrolled_on');
                $from = collect([$first, $enrolled])->filter()->map(fn ($x) => Carbon::parse($x))->min();
                $d = $from ? (int) $from->startOfDay()->diffInDays($local->copy()->startOfDay()) : 0;

                return [$this->cmp($d, $c['op'], $c['value']), "It is $d days since the guest's first activity."];
            case 'place_of_sale':
                $code = strtoupper((string) ($ctx['site']->code ?? ''));

                return [in_array($code, $c['codes'], true), 'This outlet ('.$code.') is not one of '.implode(', ', $c['codes']).'.'];
            case 'account_balance':
                $p = DB::table('wallet_programs')->where('code', $c['program'])->first();
                $a = $p ? DB::table('wallet_accounts')->where('program_id', $p->id)->where('customer_id', $ctx['customer']->id)->where('status', 'active')->first() : null;
                $bal = $a ? app(WalletService::class)->available($a->id) : 0;

                return [$this->cmp($bal, $c['op'], $c['value']), 'The wallet balance is '.$bal.'.'];
            case 'items_over_period':
                $q = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.customer_id', $ctx['customer']->id)->where('sales.status', 'closed')
                    ->where('sales.closed_at', '>=', $local->copy()->subDays($c['days'])->utc())
                    ->where(fn ($w) => $w->whereIn(DB::raw('upper(sale_lines.sku)'), $c['skus'] ?: ['-'])->orWhereIn(DB::raw('lower(sale_lines.category)'), array_map('mb_strtolower', $c['categories']) ?: ['-']))->sum('sale_lines.qty');

                return [$this->cmp((float) $q, $c['op'], $c['value']), 'The guest bought '.(float) $q.' of those items in '.$c['days'].' days.'];
            case 'coupon':
                $v = $this->couponFor($ctx['customer'], $c['codes'], $total, $local);

                return [$v !== null, 'The guest holds no valid coupon for '.implode(' / ', $c['codes']).'.'];
            case 'gift_card_series':
                return [in_array(strtoupper((string) ($order['gift_card_series'] ?? '')), $c['codes'], true), 'The order is not paid with a gift card of series '.implode(' / ', $c['codes']).'.'];
            case 'campaign_activated':
                return [(bool) array_intersect($c['codes'], $ctx['applied']), 'None of '.implode(' / ', $c['codes']).' has applied on this order.'];
            case 'guest_in_category':
                return [(bool) array_intersect($c['codes'], $ctx['cats']), 'The guest is not in '.implode(' / ', $c['codes']).'.'];
            case 'guest_not_in_category':
                return [! array_intersect($c['codes'], $ctx['cats']), 'The guest belongs to an excluded category.'];
            case 'item_in_order':
                $q = collect($lines)->filter(fn ($l) => in_array(strtoupper((string) ($l['sku'] ?? '')), $c['skus'], true))->sum(fn ($l) => (float) ($l['qty'] ?? 1));

                return [$q >= $c['min_qty'], 'Only '.$q.' of the listed items are on the order (need '.$c['min_qty'].').'];
            case 'category_in_order':
                $cats = array_map('mb_strtolower', $c['categories']);
                $q = collect($lines)->filter(fn ($l) => in_array(mb_strtolower((string) ($l['category'] ?? '')), $cats, true))->sum(fn ($l) => (float) ($l['qty'] ?? 1));

                return [$q >= $c['min_qty'], 'Only '.$q.' items from those categories are on the order (need '.$c['min_qty'].').'];
        }

        return [false, 'Unknown condition.'];
    }

    // ------------------------------------------------------------ commit and reverse (from the closed sale)

    /**
     * The till closed an order with these campaigns applied. Judged again on the exact versions quoted, once per order and campaign. Never fails the sale.
     *
     * @param  list<array{campaign_id: int, version: int, discount_cents?: int}>  $applied
     * @param  array<string, mixed>  $order  order_type, total_cents, lines, at
     */
    public function commit(Site $site, int $posOrderId, Customer $customer, array $applied, array $order): void
    {
        $acct = LoyaltyAccount::where('customer_id', $customer->id)->first();
        $rule = app(LoyaltyService::class)->ruleOn(now()->toDateString());
        foreach ($applied as $a) {
            $ver = DB::table('loyalty_campaign_versions')->where('campaign_id', $a['campaign_id'])->where('version', $a['version'])->first();
            $camp = LoyaltyCampaign::find($a['campaign_id']);
            if (! $ver || ! $camp || DB::table('loyalty_campaign_runs')->where('site_id', $site->id)->where('pos_order_id', $posOrderId)->where('campaign_id', $camp->id)->exists()) {
                continue;
            }
            $def = json_decode((string) $ver->definition, true);
            $res = $this->evaluate($site, $customer, $order + ['at' => now()], [['id' => $camp->id, 'code' => $camp->code, 'name' => $ver->name, 'version' => $ver->version, 'stack_group' => null, 'exclusive' => false, 'definition' => $def]]);
            $bonus = (int) $res['bonus_points'];
            $effects = $res['offers'][0]['effects'] ?? [];
            DB::transaction(function () use ($site, $posOrderId, $customer, $camp, $a, $res, $bonus, $acct, $rule, $def, $order) {
                DB::table('loyalty_campaign_runs')->insert(['site_id' => $site->id, 'pos_order_id' => $posOrderId, 'customer_id' => $customer->id, 'campaign_id' => $camp->id, 'version' => $a['version'], 'status' => 'applied',
                    'discount_cents' => (int) ($a['discount_cents'] ?? 0), 'bonus_points' => $bonus, 'outcome' => json_encode(['trace' => $res['trace'], 'gifts' => $res['gifts']]), 'applied_at' => now()]);
                foreach ((array) ($def['conditions'] ?? []) as $cond) {
                    if (($cond['type'] ?? '') === 'coupon') {
                        $this->consumeCoupon($site, $posOrderId, $customer, $camp, $cond['codes'], (int) ($order['total_cents'] ?? 0));
                    }
                }
                if ($bonus > 0 && $acct && $acct->status === 'active') {
                    LoyaltyLedger::create(['loyalty_account_id' => $acct->id, 'type' => 'bonus', 'points' => $bonus, 'site_id' => $site->id, 'source_key' => "camp:{$site->id}:{$posOrderId}:{$camp->id}", 'reference' => $camp->code,
                        'reason' => mb_substr('Campaign: '.$camp->name, 0, 255), 'expires_on' => $rule?->expiry_months ? now()->addMonths($rule->expiry_months)->toDateString() : null]);
                }
            });
            $this->runEffects($site, $posOrderId, $customer, $camp, $effects);
            app(LoyaltyEvents::class)->emit('points.earned', ['customer_id' => $customer->id, 'campaign' => $camp->code, 'points' => $bonus, 'order_ref' => $posOrderId, 'site_id' => $site->id], "camp:{$site->id}:{$posOrderId}:{$camp->id}");
        }
    }

    /** Judges a campaign's guest conditions with no order (used by the scheduled actions). @return array{0: bool, 1: string} */
    public function guestPasses(Site $site, Customer $c, array $def, Carbon $at): array
    {
        $ctx = $this->context($c, $at->copy()->setTimezone($site->timezone ?: 'UTC')) + ['site' => $site, 'applied' => []];
        $def['conditions'] = array_values(array_filter((array) ($def['conditions'] ?? []), fn ($x) => ! in_array($x['type'], ['order_amount', 'order_type', 'item_in_order', 'category_in_order', 'coupon', 'gift_card_series', 'campaign_activated'], true)));

        return $this->passes($def + ['mode' => 'all'], $ctx, [], 0);
    }

    /** The guest's usable coupon for these campaign tags, or null. A coupon is a voucher whose campaign tag matches and that is issued to this guest. */
    private function couponFor(?Customer $c, array $codes, int $total, Carbon $local): ?object
    {
        if (! $c) {
            return null;
        }
        $day = $local->toDateString();

        return DB::table('vouchers')->where('status', 'issued')->where('customer_id', $c->id)->whereIn(DB::raw('upper(campaign)'), $codes)
            ->whereColumn('uses', '<', 'max_uses')->where('min_spend_cents', '<=', $total)
            ->where(fn ($w) => $w->whereNull('valid_from')->orWhere('valid_from', '<=', $day))->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $day))
            ->orderBy('valid_to')->orderBy('id')->first();
    }

    /** Spend the coupon once for this order. The redemption key is unique, so a repeat commit cannot burn a second one. */
    private function consumeCoupon(Site $site, int $posOrderId, Customer $c, LoyaltyCampaign $camp, array $codes, int $total): void
    {
        $key = "camp:{$site->id}:{$posOrderId}:{$camp->id}:coupon";
        if (DB::table('voucher_redemptions')->where('idempotency_key', $key)->exists()) {
            return;
        }
        $v = $this->couponFor($c, $codes, $total, now());
        if (! $v) {
            return;
        }
        $n = DB::table('vouchers')->where('id', $v->id)->whereColumn('uses', '<', 'max_uses')->increment('uses');
        if ($n) {
            DB::table('voucher_redemptions')->insert(['voucher_id' => $v->id, 'idempotency_key' => $key, 'site_id' => $site->id, 'order_ref' => (string) $posOrderId, 'order_total_cents' => $total, 'amount_cents' => 0, 'status' => 'applied']);
        }
    }

    /** What a campaign does to the guest besides the bill: category changes, wallet top-ups, messages. Each is keyed so a repeat does nothing. @param list<array<string, mixed>> $effects */
    private function runEffects(Site $site, int $posOrderId, Customer $c, LoyaltyCampaign $camp, array $effects): void
    {
        foreach ($effects as $i => $fx) {
            try {
                $key = "camp:{$site->id}:{$posOrderId}:{$camp->id}:fx{$i}";
                switch ($fx['type']) {
                    case 'assign_category':
                        app(CustomerCategories::class)->assign($c, $fx['code'], 'campaign', $camp->id, 'Campaign '.$camp->code, $fx['days'] ?? null);
                        break;
                    case 'exclude_category':
                        app(CustomerCategories::class)->exclude($c, $fx['code'], 'campaign', $camp->id, 'Campaign '.$camp->code, $fx['then'] ?? null);
                        break;
                    case 'topup_account':
                        $p = DB::table('wallet_programs')->where('code', $fx['program'])->where('type', 'deposit')->first();
                        if ($p && app(WalletService::class)->applies($p, $site)) {
                            $a = app(WalletService::class)->openAccount($p, $c);
                            app(WalletService::class)->topUp($a->id, (int) $fx['amount'], $key, $site->id, null, 'Campaign: '.$camp->name, false, 'bonus');
                        }
                        break;
                    case 'send_message':
                        $first = explode(' ', trim($c->display_name))[0] ?? '';
                        $acct = LoyaltyAccount::where('customer_id', $c->id)->first();
                        $text = \App\Services\Messaging\Messenger::render($fx['text'], ['name' => $first, 'site' => $site->name, 'points' => $acct ? app(LoyaltyService::class)->balance($acct) : 0]);
                        if ($fx['channel'] === 'webhook') {
                            app(LoyaltyEvents::class)->emit('campaign.message', ['customer_id' => $c->id, 'text' => $text, 'campaign' => $camp->code], $key);
                        } else {
                            app(\App\Services\Messaging\Messenger::class)->queueToCustomer($fx['channel'], 'campaign', $c, $text, $key, $site);
                        }
                        break;
                }
            } catch (\Throwable $e) {
                report($e);   // a failed side effect never undoes the sale or the other effects
            }
        }
    }

    /** The order was voided: take back the bonus points its campaigns gave. */
    public function reverseOrder(Site $site, int $posOrderId): void
    {
        foreach (DB::table('loyalty_campaign_runs')->where('site_id', $site->id)->where('pos_order_id', $posOrderId)->where('status', 'applied')->get() as $r) {
            DB::transaction(function () use ($site, $posOrderId, $r) {
                $entry = LoyaltyLedger::where('source_key', "camp:{$site->id}:{$posOrderId}:{$r->campaign_id}")->first();
                if ($entry && ! LoyaltyLedger::where('reverses_id', $entry->id)->exists()) {
                    LoyaltyLedger::create(['loyalty_account_id' => $entry->loyalty_account_id, 'type' => 'reversal', 'points' => -$entry->points, 'site_id' => $site->id, 'reverses_id' => $entry->id, 'reference' => $entry->reference, 'reason' => 'Order voided']);
                }
                DB::table('loyalty_campaign_runs')->where('id', $r->id)->update(['status' => 'reversed', 'reversed_at' => now()]);
            });
        }
    }
}
