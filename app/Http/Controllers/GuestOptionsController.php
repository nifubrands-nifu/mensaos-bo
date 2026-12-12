<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\Site;
use App\Services\Audit;
use App\Services\BirthdayReminders;
use App\Services\CustomerExperience;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Guest programme options that are not a campaign: which guests tills keep, SMS credit alert, two-step sign-in policy, birthday lists. */
class GuestOptionsController extends Controller
{
    public function show(Request $r)
    {
        $sites = Site::visibleTo($r->user())->orderBy('name')->get();

        return view('loyalty.options', ['sites' => $sites, 'bd' => DB::table('birthday_reminders')->whereIn('site_id', $sites->pluck('id'))->get()->keyBy('site_id'),
            's' => ['scope' => Setting::get('customer_sync_scope') ?: 'all', 'sms' => Setting::get('sms_low_balance_threshold'), 'sms_to' => Setting::get('sms_low_balance_email'), 'mfa' => (bool) Setting::get('mfa_required')]]);
    }

    public function save(Request $r)
    {
        $in = $r->validate(['customer_sync_scope' => ['required', 'in:all,visited'], 'sms_low_balance_threshold' => ['nullable', 'numeric', 'min:0'], 'sms_low_balance_email' => ['nullable', 'email', 'max:160']]);
        if ($r->filled('sms_low_balance_threshold') && ! $r->filled('sms_low_balance_email')) {
            return back()->withErrors(['sms_low_balance_email' => 'Give the email address that should get the alert.']);
        }
        Setting::put('customer_sync_scope', $in['customer_sync_scope']);
        Setting::put('sms_low_balance_threshold', $r->filled('sms_low_balance_threshold') ? (float) $in['sms_low_balance_threshold'] : null);
        Setting::put('sms_low_balance_email', $in['sms_low_balance_email'] ?? null);
        Setting::put('mfa_required', $r->boolean('mfa_required'));
        Audit::record('settings.guest_options', 'setting', null, null, ['scope' => $in['customer_sync_scope'], 'mfa_required' => $r->boolean('mfa_required')]);

        return back()->with('ok', 'Saved.');
    }

    /** The Customer Experience app: which sections it shows, the topics a member can pick, and the privacy notice they accept. */
    public function experience(Request $r)
    {
        $in = $r->validate(['topics' => ['nullable', 'string', 'max:600'], 'privacy_notice' => ['nullable', 'string', 'max:6000']]);
        Setting::put('member_experience_features', json_encode(collect(array_keys(CustomerExperience::FEATURES))->mapWithKeys(fn ($k) => [$k => $r->boolean('f_'.$k)])->all()));
        Setting::put('member_interest_topics', trim((string) ($in['topics'] ?? '')) ?: null);
        $new = trim((string) ($in['privacy_notice'] ?? ''));
        if ($new !== trim((string) Setting::get('member_privacy_notice'))) {
            Setting::put('member_privacy_notice', $new ?: null);
            Setting::put('member_privacy_version', (string) (((int) Setting::get('member_privacy_version') ?: 1) + 1));   // members are asked to accept the new wording
        }
        Audit::record('settings.member_experience', 'setting', null, null, ['topics' => CustomerExperience::topics()]);

        return back()->with('ok', 'Customer Experience settings saved.');
    }

    public function birthday(Request $r, Site $site, BirthdayReminders $svc)
    {
        Site::visibleTo($r->user())->findOrFail($site->id);
        $r->validate(['interval_days' => ['required', 'integer', 'min:1', 'max:45'], 'days_ahead' => ['required', 'integer', 'min:1', 'max:45'], 'recipient' => ['nullable', 'email', 'max:160']]);
        try {
            $cfg = $svc->save($site, $r->only('interval_days', 'days_ahead', 'recipient') + ['enabled' => $r->boolean('enabled')]);
            if ($r->has('test')) {
                $cfg->recipient ?: throw new ApiError('Give an email address first.', 'VALIDATION_FAILED', 422);
                $n = $svc->send($site, $cfg, true);

                return back()->with('ok', "Test sent to {$cfg->recipient} ({$n} birthday".($n === 1 ? '' : 's').' listed).');
            }
        } catch (ApiError $e) {
            return back()->withErrors(['x' => $e->getMessage()]);
        }

        return back()->with('ok', "{$site->name} birthday list saved.");
    }
}
