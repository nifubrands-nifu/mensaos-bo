<?php

namespace App\Services;

use App\Mail\StaffNoticeMail;
use App\Models\Integration;
use App\Models\Setting;
use App\Services\Messaging\AfricasTalkingSms;
use App\Services\Ops\IntegrationService;
use Illuminate\Support\Facades\Mail;

/** Tells the person in settings when the SMS credit runs low, at most once every 24 hours. Settings: sms_low_balance_threshold (blank = off), sms_low_balance_email. */
class SmsBalanceMonitor
{
    /** @return string sent|ok|off|unreadable|quiet|no_service */
    public function check(): string
    {
        $limit = Setting::get('sms_low_balance_threshold');
        $to = (string) Setting::get('sms_low_balance_email');
        if ($limit === null || $limit === '' || $to === '') {
            return 'off';
        }
        $i = Integration::where('adapter', 'sms_africastalking')->where('status', 'enabled')->orderBy('id')->first();
        if (! $i) {
            return 'no_service';
        }
        $bal = (new AfricasTalkingSms)->balance($i, app(IntegrationService::class)->activeSecrets($i));
        if ($bal === null) {
            return 'unreadable';
        }
        if ($bal > (float) $limit) {
            return 'ok';
        }
        $last = Setting::get('sms_low_balance_alerted_at');
        if ($last && now()->diffInHours(\Illuminate\Support\Carbon::parse($last)) < 24) {
            return 'quiet';
        }
        Mail::to($to)->send(new StaffNoticeMail('SMS credit is low', "The SMS balance is {$bal}, at or below your alert level of {$limit}. Top up so guest messages keep going out."));
        Setting::put('sms_low_balance_alerted_at', now()->toIso8601String());

        return 'sent';
    }
}
