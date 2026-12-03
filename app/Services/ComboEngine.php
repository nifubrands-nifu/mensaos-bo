<?php

namespace App\Services;

use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Combos: a set of items sold at one package price. The engine works out how many combos an order holds without using the same unit twice, and which units went where,
 * so the saving can be shown, audited and taken back if the order is voided. Prices are whole minor units.
 *
 * Which units fill a group: the dearest first, so the guest gets the biggest saving. A combo whose package price is not below the items' price saves nothing and is skipped.
 */
class ComboEngine
{
    // ------------------------------------------------------------ authoring

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public function cleanGroups(array $in): array
    {
        $groups = [];
        foreach ((array) ($in['groups'] ?? []) as $g) {
            $skus = array_values(array_filter(array_map(fn ($x) => strtoupper(trim((string) $x)), (array) ($g['skus'] ?? []))));
            $cats = array_values(array_filter(array_map(fn ($x) => trim((string) $x), (array) ($g['categories'] ?? []))));
            if (! $skus && ! $cats) {
                throw new ApiError('Each group needs item codes or categories.', 'VALIDATION_FAILED', 422);
            }
            $groups[] = ['name' => mb_substr(trim((string) ($g['name'] ?? '')) ?: 'Group '.(count($groups) + 1), 0, 40), 'skus' => $skus, 'categories' => $cats, 'qty' => max(1, min(20, (int) ($g['qty'] ?? 1)))];
        }
        $groups ?: throw new ApiError('A combo needs at least one group.', 'VALIDATION_FAILED', 422);

        return $groups;
    }

    /** @param array<string, mixed> $in */
    public function save(User $by, ?object $combo, array $in): object
    {
        $by->allows('loyalty.manage') || throw new ApiError('You may not change combos.', 'FORBIDDEN', 403);
        $groups = $this->cleanGroups($in);
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        preg_match('/^[A-Z0-9_-]{2,30}$/', $code) || throw new ApiError('A code uses letters, digits, dash and underscore.', 'VALIDATION_FAILED', 422);
        DB::table('combos')->where('code', $code)->when($combo, fn ($q) => $q->where('id', '!=', $combo->id))->exists() && throw new ApiError('That code is already used.', 'DUPLICATE', 409);
        $price = (int) $in['price_cents'];
        $price > 0 || throw new ApiError('Set the package price.', 'VALIDATION_FAILED', 422);
        $f = ['code' => $code, 'name' => mb_substr(trim((string) $in['name']), 0, 100), 'priority' => (int) ($in['priority'] ?? 100), 'price_cents' => $price, 'groups' => json_encode($groups), 'max_per_order' => max(1, min(50, (int) ($in['max_per_order'] ?? 1))),
            'auto' => (bool) ($in['auto'] ?? false), 'order_types' => ! empty($in['order_types']) ? json_encode(array_values((array) $in['order_types'])) : null, 'starts_on' => $in['starts_on'] ?: null, 'ends_on' => $in['ends_on'] ?: null,
            'site_ids' => ! empty($in['site_ids']) ? json_encode(array_map('intval', (array) $in['site_ids'])) : null, 'chain_id' => ! empty($in['chain_id']) ? (int) $in['chain_id'] : null, 'updated_at' => now()];

        return DB::transaction(function () use ($by, $combo, $f) {
            if ($combo) {
                $changed = $combo->groups !== $f['groups'] || (int) $combo->price_cents !== $f['price_cents'] || $combo->name !== $f['name'];
                DB::table('combos')->where('id', $combo->id)->update($f + ['version' => $combo->version + ($changed ? 1 : 0)]);
                $id = $combo->id;
            } else {
                $id = DB::table('combos')->insertGetId($f + ['status' => 'draft', 'version' => 1, 'created_by' => $by->id, 'created_at' => now()]);
            }
            $c = DB::table('combos')->find($id);
            DB::table('combo_versions')->updateOrInsert(['combo_id' => $id, 'version' => $c->version], ['name' => $c->name, 'definition' => json_encode(['price_cents' => $c->price_cents, 'groups' => json_decode($c->groups, true), 'max_per_order' => $c->max_per_order]), 'created_at' => now()]);
            Audit::record('combo.save', 'combo', $id, null, ['code' => $c->code, 'version' => $c->version], null, null, $by->id);

            return $c;
        });
    }

    public function setStatus(User $by, int $id, string $to): void
    {
        $by->allows('loyalty.manage') || throw new ApiError('You may not change combos.', 'FORBIDDEN', 403);
        in_array($to, ['active', 'paused', 'archived', 'draft'], true) || throw new ApiError('Unknown status.', 'VALIDATION_FAILED', 422);
        DB::table('combos')->where('id', $id)->update(['status' => $to, 'updated_at' => now()]);
        Audit::record('combo.status', 'combo', $id, null, ['status' => $to], null, null, $by->id);
    }

    // ------------------------------------------------------------ assembling

    /** @return list<object> */
    public function activeFor(Site $site, ?string $orderType, Carbon $at, bool $autoOnly = false): array
    {
        $d = $at->copy()->setTimezone($site->timezone ?: 'UTC')->toDateString();

        return DB::table('combos')->where('status', 'active')->when($autoOnly, fn ($q) => $q->where('auto', true))->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $d))->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $d))
            ->orderBy('priority')->orderBy('id')->get()->filter(function ($c) use ($site, $orderType) {
                $sites = $c->site_ids ? json_decode($c->site_ids, true) : null;
                $types = $c->order_types ? array_map('strtolower', json_decode($c->order_types, true)) : null;
                $scope = $sites ? in_array($site->id, $sites, true) : (! $c->chain_id || (int) $c->chain_id === (int) $site->chain_id);

                return $scope && (! $types || in_array(strtolower((string) $orderType), $types, true));
            })->values()->all();
    }

    /**
     * @param  list<array{id?: int|string, sku?: ?string, category?: ?string, qty?: float, unit_price_cents?: int}>  $lines
     * @return array{combos: list<array<string, mixed>>, saving_cents: int}
     */
    public function assemble(Site $site, ?string $orderType, array $lines, ?Carbon $at = null, bool $autoOnly = false, ?array $definitions = null): array
    {
        // Whole units, each with its price. A unit is used at most once across every combo.
        $units = [];
        foreach ($lines as $idx => $l) {
            $price = (int) ($l['unit_price_cents'] ?? 0);
            for ($q = 0, $n = (int) floor((float) ($l['qty'] ?? 1)); $q < $n; $q++) {
                $units[] = ['line' => (string) ($l['id'] ?? $idx), 'sku' => strtoupper((string) ($l['sku'] ?? '')), 'cat' => mb_strtolower((string) ($l['category'] ?? '')), 'price' => $price, 'used' => false];
            }
        }
        $out = [];
        $total = 0;
        foreach ($definitions ?? $this->activeFor($site, $orderType, $at ?? now(), $autoOnly) as $combo) {
            $groups = is_string($combo->groups ?? null) ? json_decode($combo->groups, true) : $combo->groups;
            $price = (int) $combo->price_cents;
            $times = 0;
            $alloc = [];
            $orig = 0;
            while ($times < (int) $combo->max_per_order) {
                $picked = [];
                $ok = true;
                foreach ($groups as $gi => $g) {
                    $skus = array_map('strtoupper', $g['skus'] ?? []);
                    $cats = array_map('mb_strtolower', $g['categories'] ?? []);
                    $cands = [];
                    foreach ($units as $ui => $u) {
                        if (! $u['used'] && ! isset($picked[$ui]) && (in_array($u['sku'], $skus, true) || in_array($u['cat'], $cats, true))) {
                            $cands[$ui] = $u['price'];
                        }
                    }
                    arsort($cands);
                    if (count($cands) < (int) $g['qty']) {
                        $ok = false;
                        break;
                    }
                    foreach (array_slice(array_keys($cands), 0, (int) $g['qty']) as $ui) {
                        $picked[$ui] = $gi;
                    }
                }
                if (! $ok) {
                    break;
                }
                $sum = array_sum(array_map(fn ($ui) => $units[$ui]['price'], array_keys($picked)));
                if ($sum <= $price) {
                    break;   // no saving: leave the items alone
                }
                foreach ($picked as $ui => $gi) {
                    $units[$ui]['used'] = true;
                    $alloc[] = ['line' => $units[$ui]['line'], 'group' => $groups[$gi]['name'], 'qty' => 1, 'price' => $units[$ui]['price']];
                }
                $orig += $sum;
                $times++;
            }
            if ($times > 0) {
                $saving = $orig - $price * $times;
                $total += $saving;
                $out[] = ['combo_id' => (int) $combo->id, 'version' => (int) $combo->version, 'code' => $combo->code, 'name' => $combo->name, 'times' => $times, 'original_cents' => $orig, 'package_cents' => $price * $times, 'saving_cents' => $saving, 'allocations' => $alloc];
            }
        }

        return ['combos' => $out, 'saving_cents' => $total];
    }

    // ------------------------------------------------------------ closed order

    /** The till closed an order with these combos. Booked once per order and combo, on the exact version quoted. @param list<array<string, mixed>> $applied */
    public function commit(Site $site, int $posOrderId, array $applied): void
    {
        foreach ($applied as $a) {
            DB::table('combo_allocations')->insertOrIgnore(['site_id' => $site->id, 'pos_order_id' => $posOrderId, 'combo_id' => (int) $a['combo_id'], 'version' => (int) $a['version'], 'times' => (int) $a['times'], 'original_cents' => (int) $a['original_cents'],
                'package_cents' => (int) $a['package_cents'], 'saving_cents' => (int) $a['saving_cents'], 'allocations' => json_encode($a['allocations'] ?? []), 'status' => 'applied', 'created_at' => now()]);
        }
    }

    public function reverseOrder(Site $site, int $posOrderId): void
    {
        DB::table('combo_allocations')->where('site_id', $site->id)->where('pos_order_id', $posOrderId)->where('status', 'applied')->update(['status' => 'reversed']);
    }
}
