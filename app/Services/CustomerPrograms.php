<?php

namespace App\Services;

use App\Models\CorporateAccount;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedger;
use App\Models\Voucher;
use Illuminate\Support\Facades\DB;

/** What ties a customer to money or points, so a merge or an erasure cannot quietly strand it. */
class CustomerPrograms
{
    public static function blocker(int $customerId): ?string
    {
        if (CorporateAccount::where('customer_id', $customerId)->where('status', '!=', 'closed')->exists()) {
            return 'This customer has a corporate account. Close it (balance zero) first.';
        }
        $la = LoyaltyAccount::where('customer_id', $customerId)->where('status', '!=', 'closed')->first();
        if ($la && (int) LoyaltyLedger::where('loyalty_account_id', $la->id)->sum('points') !== 0) {
            return 'This customer has loyalty points. Bring them to zero (with a reason) or close the loyalty account first.';
        }
        if (Voucher::where('customer_id', $customerId)->where('status', 'issued')->whereColumn('uses', '<', 'max_uses')->exists()) {
            return 'Vouchers are issued to this customer. Void them first.';
        }
        if (DB::table('account_people')->where('customer_id', $customerId)->where('is_active', true)->exists()) {
            return 'This customer is an authorised person on a corporate account. Remove them from it first.';
        }

        if (DB::table('events')->where('customer_id', $customerId)->whereIn('status', ['enquiry', 'quoted', 'confirmed', 'completed'])->exists()) {
            return 'This customer has an event that is not finished (enquiry, quoted, confirmed or not yet invoiced).';
        }
        if (DB::table('event_ledger')->join('events', 'events.id', '=', 'event_ledger.event_id')->where('events.customer_id', $customerId)->sum('event_ledger.amount_cents') != 0) {
            return 'Money is held for an event of this customer. Refund or apply it first.';
        }
        if (DB::table('reservations')->where('customer_id', $customerId)->whereIn('status', ['requested', 'confirmed', 'seated'])->where('starts_at', '>', now()->subHours(6))->exists()) {
            return 'This customer has an upcoming reservation. Cancel it first.';
        }

        return null;
    }
}
