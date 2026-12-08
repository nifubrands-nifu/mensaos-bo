<?php

namespace Database\Seeders;

use App\Models\ConfigEntry;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** The first owner (from BO_OWNER_EMAIL / BO_OWNER_PASSWORD) and a starter Sale Manager configuration to edit. */
    public function run(): void
    {
        $email = env('BO_OWNER_EMAIL', 'owner@example.com');
        $pw = env('BO_OWNER_PASSWORD');
        if (! User::where('email', $email)->exists()) {
            if (! $pw) {
                $this->command?->warn('Set BO_OWNER_PASSWORD (10+ characters) in .env, then run db:seed again to create the owner.');
            } else {
                User::create(['name' => 'Owner', 'email' => $email, 'password' => $pw, 'role' => 'owner', 'all_sites' => true, 'is_active' => true]);
            }
        }
        if (ConfigEntry::count() === 0) {
            $rows = [
                ['currency', 'KES', 'Kenyan shilling', ['symbol' => 'KSh', 'minor_units' => 2, 'is_base' => true]],
                ['payment_type', 'CASH', 'Cash', ['family' => 'cash', 'plugin_id' => 'cash', 'gives_change' => true, 'requires_reference' => false]],
                ['payment_type', 'CARD', 'Card (slip)', ['family' => 'card', 'requires_reference' => true]],
                ['payment_type', 'MPESA_MANUAL', 'M-Pesa (till number)', ['family' => 'mobile_money', 'requires_reference' => true]],
                ['payment_type', 'VOUCHER', 'Ticket voucher', ['family' => 'voucher', 'requires_reference' => true, 'redeem' => 'voucher']],
                ['payment_type', 'COUPON', 'Coupon', ['family' => 'voucher', 'requires_reference' => true, 'redeem' => 'coupon']],
                ['payment_type', 'POINTS', 'Loyalty points', ['family' => 'other', 'requires_reference' => true, 'redeem' => 'points']],
                ['movement_type', 'FLOAT', 'Opening float', ['direction' => 'in', 'requires_reason' => true, 'requires_approval' => false]],
                ['movement_type', 'PAID_OUT', 'Paid out', ['direction' => 'out', 'requires_reason' => true, 'requires_approval' => false]],
                ['order_type', 'DINE_IN', 'Dine-in', ['pos_type' => 'table', 'service_fee' => true, 'requires_table' => true]],
                ['order_type', 'TAB', 'Bar tab', ['pos_type' => 'tab']],
                ['order_type', 'TAKEAWAY', 'Takeaway', ['pos_type' => 'takeout']],
                ['void_reason', 'MISTAKE', 'Entered by mistake', ['allow_house' => true]],
                ['void_reason', 'GUEST_CHANGED_MIND', 'Guest changed their mind', ['allow_house' => true, 'writes_off_stock' => true]],
                ['void_reason', 'KITCHEN_ERROR', 'Kitchen error', ['allow_house' => true, 'writes_off_stock' => true, 'requires_comment' => true]],
            ];
            foreach ($rows as [$entity, $code, $name, $data]) {
                ConfigEntry::create(['entity' => $entity, 'code' => $code, 'name' => $name, 'data' => $data, 'is_active' => true]);
            }
        }
        $this->call(StarterSetupSeeder::class);
        $this->call(StarterInventorySeeder::class);   // stock, recipes and semi-finished items for that menu, so sales visibly take stock out   // floor, menu, production places, price list, till users: seeded here and synced to the tills
    }
}
