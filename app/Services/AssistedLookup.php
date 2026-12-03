<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\Site;
use App\Services\Messaging\Messenger;
use App\Services\Messaging\Phone;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * The guest has no card or QR. The cashier types the guest's phone; we text a 6-digit code to that number; the guest reads it out; only then does the till learn who they are.
 * Never says whether a number is known (the answer to "start" is always the same). Codes live 5 minutes, allow 5 tries and work once.
 */
class AssistedLookup
{
    public const TTL_MINUTES = 5;
    public const MAX_TRIES = 5;

    public function start(Site $site, string $phone): array
    {
        $e = Phone::e164($phone) ?? throw new ApiError('That is not a valid phone number.', 'BAD_NUMBER', 422);
        $norm = ltrim($e, '+');
        if (DB::table('customer_assist_codes')->where('site_id', $site->id)->where('phone', $norm)->where('created_at', '>', now()->subMinute())->exists()) {
            throw new ApiError('A code was just sent. Wait a minute before asking for another.', 'TOO_SOON', 429);
        }
        $c = $this->find($norm);
        if ($c) {
            $code = (string) random_int(100000, 999999);
            DB::table('customer_assist_codes')->where('site_id', $site->id)->where('phone', $norm)->whereNull('used_at')->update(['used_at' => now()]);   // a new code cancels the old one
            DB::table('customer_assist_codes')->insert(['site_id' => $site->id, 'phone' => $norm, 'code_hash' => Hash::make($code), 'attempts' => 0, 'expires_at' => now()->addMinutes(self::TTL_MINUTES), 'created_at' => now(), 'updated_at' => now()]);
            app(Messenger::class)->queue('sms', 'otp', $e, "Your {$site->name} code is {$code}. Give it to the cashier only. It expires in ".self::TTL_MINUTES.' minutes.', 'assist:'.$site->id.':'.$norm.':'.now()->timestamp, $c->id, $site->id);
        } else {
            DB::table('customer_assist_codes')->insert(['site_id' => $site->id, 'phone' => $norm, 'code_hash' => Hash::make(bin2hex(random_bytes(8))), 'attempts' => self::MAX_TRIES, 'expires_at' => now()->addMinutes(self::TTL_MINUTES), 'used_at' => now(), 'created_at' => now(), 'updated_at' => now()]);   // same timing and shape for an unknown number
        }

        return ['sent' => true, 'expires_in_seconds' => self::TTL_MINUTES * 60];
    }

    /** @return array{number: string, name: string, card_number: ?string} */
    public function verify(Site $site, string $phone, string $code): array
    {
        $e = Phone::e164($phone) ?? throw new ApiError('That code did not work.', 'BAD_CODE', 422);
        $norm = ltrim($e, '+');
        $row = DB::table('customer_assist_codes')->where('site_id', $site->id)->where('phone', $norm)->orderByDesc('id')->first();
        $bad = fn () => new ApiError('That code did not work.', 'BAD_CODE', 422);
        if (! $row || $row->used_at || $row->attempts >= self::MAX_TRIES || now()->gt($row->expires_at)) {
            throw $bad();
        }
        DB::table('customer_assist_codes')->where('id', $row->id)->increment('attempts');
        if (! Hash::check(trim($code), $row->code_hash)) {
            throw $bad();
        }
        $claimed = DB::table('customer_assist_codes')->where('id', $row->id)->whereNull('used_at')->update(['used_at' => now()]);
        $c = $claimed ? $this->find($norm) : null;
        if (! $c) {
            throw $bad();
        }
        Audit::record('customer.assisted_lookup', 'customer', $c->id, null, ['site_id' => $site->id]);

        return ['number' => $c->number, 'name' => $c->display_name, 'card_number' => $c->card_number];
    }

    private function find(string $norm): ?Customer
    {
        $id = CustomerContact::whereIn('kind', ['phone', 'whatsapp'])->where('normalized', $norm)->where('is_active', true)->value('customer_id');

        return $id ? Customer::where('id', $id)->where('status', 'active')->first() : null;
    }
}
