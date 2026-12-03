<?php

namespace App\Services;

use App\Models\AccountPerson;
use App\Models\CorporateAccount;
use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\Setting;

/**
 * What a till may keep to recognise a customer when the Back Office cannot be reached: the least that is needed, and no contact details.
 * Balances are given "as of" a time and are never promised: points, vouchers and gift cards are decided online. Offline the till may only
 * charge an account up to its offline limit per sale; the charge is checked when it arrives.
 */
class CustomerFeedService
{
    /** @return array{checksum: string, customers: list<array<string, mixed>>, max_age_hours: int} */
    public function feed(?\App\Models\Site $site = null): array
    {
        $loy = app(LoyaltyService::class);
        $acc = app(CorporateAccountService::class);
        $ids = collect()
            ->merge(LoyaltyAccount::whereIn('status', ['active', 'suspended'])->pluck('customer_id'))
            ->merge(CorporateAccount::where('status', '!=', 'closed')->pluck('customer_id'))
            ->merge(Customer::whereNotNull('card_number')->where('status', 'active')->pluck('id'))
            ->unique()->sort()->values();
        // Store setting "customer_sync_scope": 'visited' sends a till only the guests who have been served at that site (or hold an account or card issued to them).
        if ($site && Setting::get('customer_sync_scope') === 'visited') {
            $seen = \App\Models\Sale::where('site_id', $site->id)->whereNotNull('customer_id')->distinct()->pluck('customer_id');
            $ids = $ids->intersect($seen)->values();
        }
        $out = [];
        foreach (Customer::whereIn('id', $ids)->where('status', 'active')->orderBy('id')->get() as $c) {
            $row = ['number' => $c->number, 'name' => $c->display_name, 'type' => $c->type, 'card_number' => $c->card_number];
            $la = LoyaltyAccount::where('customer_id', $c->id)->first();
            if ($la && $la->status !== 'closed') {
                $tier = $loy->tierFor($la->id);
                $row['loyalty'] = ['status' => $la->status, 'tier' => $tier['name'] ?? null, 'points_as_of' => $loy->balance($la)];
            }
            $ca = CorporateAccount::where('customer_id', $c->id)->where('status', '!=', 'closed')->first();
            if ($ca) {
                $row['account'] = ['number' => $ca->number, 'status' => $ca->status, 'offline_limit_cents' => $ca->status === 'active' ? (int) $ca->offline_limit_cents : 0, 'available_as_of_cents' => $acc->available($ca),
                    'people' => AccountPerson::where('corporate_account_id', $ca->id)->where('is_active', true)->get()->map(fn ($p) => ['name' => $p->name, 'card_number' => $p->card_number, 'per_txn_limit_cents' => $p->per_txn_limit_cents])->all()];
            }
            $out[] = $row;
        }

        return ['checksum' => sha1(json_encode($out)), 'customers' => $out, 'max_age_hours' => (int) (Setting::get('customer_cache_max_age_hours') ?: 24)];
    }
}
