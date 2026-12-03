<?php

namespace App\Services;

use App\Models\ControlAlert;
use App\Models\SodWaiver;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Internal controls: segregation of duties (who holds two rights that should not sit together, and where one person did both sides of a transaction) and a
 * scan for suspicious activity that raises alerts, each once, for someone to review. Money is in cents.
 */
class ControlService
{
    /** pair key => [right, right, what goes wrong] */
    public const SOD = [
        'po_create_approve' => ['purchasing.manage', 'purchasing.approve', 'Raises and approves purchase orders'],
        'payment_prepare_approve' => ['finance.manage', 'finance.approve', 'Prepares and approves supplier payments'],
        'journal_post_close' => ['accounting.post', 'accounting.close', 'Posts journals and closes the month'],
        'chart_post' => ['accounting.manage', 'accounting.post', 'Changes the chart of accounts and posts journals'],
        'payroll_manage_approve' => ['payroll.manage', 'payroll.approve', 'Prepares and approves payroll'],
        'hr_payroll' => ['hr.manage', 'payroll.manage', 'Maintains employees and runs payroll'],
        'stock_receive_adjust' => ['stock.receive', 'stock.adjust', 'Receives stock and adjusts stock counts'],
        'invoice_pay' => ['purchasing.approve', 'finance.approve', 'Approves supplier invoices and releases payment'],
    ];

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    // ------------------------------------------------------------ segregation of duties

    /** @return list<array{user: User, pair: string, text: string, rights: string, waiver: ?SodWaiver}> */
    public function conflicts(): array
    {
        $waivers = SodWaiver::all()->groupBy('user_id');
        $out = [];
        foreach (User::where('is_active', true)->where('bo_access', true)->orderBy('name')->get() as $u) {
            $has = $u->permissions();
            foreach (self::SOD as $key => [$a, $b, $text]) {
                if (in_array($a, $has, true) && in_array($b, $has, true)) {
                    $w = ($waivers[$u->id] ?? collect())->firstWhere('pair_key', $key);
                    if ($w && $w->expires_on && $w->expires_on->isPast()) {
                        $w = null;
                    }
                    $out[] = ['user' => $u, 'pair' => $key, 'text' => $text, 'rights' => $a.' + '.$b, 'waiver' => $w];
                }
            }
        }

        return $out;
    }

    public function waive(User $by, User $who, string $pair, string $reason, ?string $until): SodWaiver
    {
        $this->need($by, 'accounting.manage');
        if (! isset(self::SOD[$pair])) {
            throw ValidationException::withMessages(['pair' => 'Choose a conflict.']);
        }
        if ($by->id === $who->id) {
            throw new ApiError('A conflict is accepted by someone other than the person who has it.', 'SELF_APPROVAL', 403);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Say why it is accepted and what compensates for it.']);
        }
        $exp = ($until ?? '') === '' ? null : AccountingService::parseDate($until, 'until');
        $w = SodWaiver::updateOrCreate(['user_id' => $who->id, 'pair_key' => $pair], ['reason' => mb_substr(trim($reason), 0, 255), 'approved_by' => $by->id, 'expires_on' => $exp]);
        Audit::record('sod.waive', 'user', $who->id, null, ['pair' => $pair, 'until' => $exp], $reason);

        return $w;
    }

    public function unwaive(User $by, SodWaiver $w): void
    {
        $this->need($by, 'accounting.manage');
        Audit::record('sod.unwaive', 'user', $w->user_id, ['pair' => $w->pair_key], null);
        $w->delete();
    }

    /** Transactions where one person was on both sides. @return list<array<string, mixed>> */
    public function sameHands(string $from, string $to): array
    {
        $names = User::pluck('name', 'id');
        $rows = [];
        $n = fn ($id) => $names[$id] ?? '#'.$id;
        foreach (DB::table('supplier_invoices')->whereNotNull('approved_by')->whereColumn('approved_by', 'entered_by')->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to)->get(['id', 'invoice_no', 'invoice_date', 'stated_total_cents', 'entered_by']) as $r) {
            $rows[] = ['date' => $r->invoice_date, 'what' => 'Supplier invoice entered and approved by the same person', 'ref' => $r->invoice_no, 'person' => $n($r->entered_by), 'amount' => (int) $r->stated_total_cents];
        }
        foreach (DB::table('payment_batches')->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->where(fn ($q) => $q->whereColumn('approved_by', 'created_by')->orWhereColumn('paid_by', 'created_by'))->get(['number', 'created_at', 'total_cents', 'created_by']) as $r) {
            $rows[] = ['date' => substr((string) $r->created_at, 0, 10), 'what' => 'Payment batch prepared and approved or paid by the same person', 'ref' => $r->number, 'person' => $n($r->created_by), 'amount' => (int) $r->total_cents];
        }
        foreach (DB::table('purchase_orders')->whereNotNull('approved_by')->whereColumn('approved_by', 'created_by')->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->get(['number', 'created_at', 'created_by']) as $r) {
            $rows[] = ['date' => substr((string) $r->created_at, 0, 10), 'what' => 'Purchase order raised and approved by the same person', 'ref' => (string) $r->number, 'person' => $n($r->created_by), 'amount' => 0];
        }
        usort($rows, fn ($a, $b) => $a['date'] <=> $b['date']);

        return $rows;
    }

    // ------------------------------------------------------------ suspicious activity

    private function raise(string $fp, string $rule, string $sev, ?string $type, ?string $key, ?int $user, string $summary): int
    {
        if (ControlAlert::where('fingerprint', $fp)->exists()) {
            return 0;
        }
        ControlAlert::create(['fingerprint' => $fp, 'rule' => $rule, 'severity' => $sev, 'subject_type' => $type, 'subject_key' => $key, 'user_id' => $user, 'summary' => mb_substr($summary, 0, 255), 'detected_at' => now()]);

        return 1;
    }

    /** Look at the period and raise an alert for each new finding. Safe to run again. @return array<string, int> new alerts by rule */
    public function scan(string $from, string $to): array
    {
        $new = [];
        $add = function (string $rule, int $n) use (&$new) {
            $new[$rule] = ($new[$rule] ?? 0) + $n;
        };
        $names = User::pluck('name', 'id');
        $largeAt = (int) (\App\Models\Setting::get('alert_large_cents') ?: 10000000);       // 100,000.00
        $backdays = (int) (\App\Models\Setting::get('alert_backdate_days') ?: 30);
        $reverseN = (int) (\App\Models\Setting::get('alert_reversal_count') ?: 3);
        $failN = (int) (\App\Models\Setting::get('alert_failed_logins') ?: 5);
        $manual = DB::table('journal_entries')->whereNull('source_type')->whereIn('status', ['posted', 'pending', 'approved'])->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->get(['id', 'number', 'entry_date', 'created_at', 'prepared_by', 'description']);
        $tot = DB::table('journal_lines')->whereIn('journal_entry_id', $manual->pluck('id'))->groupBy('journal_entry_id')->selectRaw('journal_entry_id as j, sum(debit_cents) as d')->pluck('d', 'j');
        foreach ($manual as $j) {
            $amt = (int) ($tot[$j->id] ?? 0);
            $at = Carbon::parse($j->created_at)->timezone(config('app.timezone'));
            $who = $names[$j->prepared_by] ?? 'someone';
            if ($at->hour >= 22 || $at->hour < 5) {
                $add('after_hours', $this->raise('after_hours:'.$j->id, 'after_hours', $amt >= $largeAt ? 'medium' : 'low', 'journal_entry', (string) $j->id, $j->prepared_by, "Manual journal {$j->number} for ".number_format($amt / 100, 2)." entered by $who at ".$at->format('H:i')));
            }
            if ($amt >= $largeAt && $amt % 100000 === 0) {
                $add('round_large', $this->raise('round_large:'.$j->id, 'round_large', 'medium', 'journal_entry', (string) $j->id, $j->prepared_by, "Large round-sum manual journal {$j->number}: ".number_format($amt / 100, 2)." entered by $who"));
            }
            if (Carbon::parse($j->entry_date)->diffInDays($at->copy()->startOfDay(), false) > $backdays) {
                $add('backdated', $this->raise('backdated:'.$j->id, 'backdated', 'medium', 'journal_entry', (string) $j->id, $j->prepared_by, "Manual journal {$j->number} dated ".substr((string) $j->entry_date, 0, 10)." entered by $who more than $backdays days later"));
            }
        }
        $rev = DB::table('audit_log')->whereIn('action', ['journal.reverse', 'invoice.void', 'ar_invoice.void', 'ar_credit.create'])->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->whereNotNull('actor_user_id')
            ->groupBy('actor_user_id', DB::raw('date(created_at)'))->havingRaw('count(*) >= ?', [$reverseN])->selectRaw('actor_user_id as u, date(created_at) as d, count(*) as n')->get();
        foreach ($rev as $r) {
            $add('reversal_burst', $this->raise('reversal_burst:'.$r->u.':'.$r->d, 'reversal_burst', 'medium', 'user', (string) $r->u, (int) $r->u, ($names[$r->u] ?? 'A user')." reversed, voided or credited $r->n documents on $r->d"));
        }
        $fails = DB::table('audit_log')->whereIn('action', ['auth.failed', 'auth.locked'])->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->groupBy('ip_address', DB::raw('date(created_at)'))->havingRaw('count(*) >= ?', [$failN])->selectRaw('ip_address as ip, date(created_at) as d, count(*) as n')->get();
        foreach ($fails as $r) {
            $add('failed_logins', $this->raise('failed_logins:'.$r->ip.':'.$r->d, 'failed_logins', 'high', null, null, null, "$r->n failed sign-ins from ".($r->ip ?: 'an unknown address')." on $r->d"));
        }
        foreach (DB::table('audit_log')->where('action', 'period.reopen')->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->get(['id', 'actor_user_id', 'after_json', 'reason', 'created_at']) as $r) {
            $add('period_reopened', $this->raise('period_reopened:'.$r->id, 'period_reopened', 'high', 'audit', (string) $r->id, $r->actor_user_id, ($names[$r->actor_user_id] ?? 'A user').' reopened a closed month'.($r->reason ? ': '.$r->reason : '')));
        }
        foreach (DB::table('audit_log')->where('action', 'authority.refused')->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->get(['id', 'actor_user_id', 'after_json']) as $r) {
            $j = json_decode((string) $r->after_json, true) ?: [];
            $add('over_limit', $this->raise('over_limit:'.$r->id, 'over_limit', 'low', 'audit', (string) $r->id, $r->actor_user_id, ($names[$r->actor_user_id] ?? 'A user').' tried to '.strtolower(AuthorityService::ACTIONS[$j['action'] ?? ''] ?? 'approve').' '.number_format(((int) ($j['amount_cents'] ?? 0)) / 100, 2).' above their limit'));
        }

        return $new;
    }

    public function review(User $by, ControlAlert $a, string $status, ?string $note): ControlAlert
    {
        $this->need($by, 'accounting.manage');
        if (! in_array($status, ['reviewed', 'dismissed', 'open'], true)) {
            throw ValidationException::withMessages(['status' => 'Choose reviewed or dismissed.']);
        }
        if ($status !== 'open' && trim((string) $note) === '') {
            throw ValidationException::withMessages(['note' => 'Say what you found.']);
        }
        if ($status !== 'open' && (int) $a->user_id === $by->id) {
            throw new ApiError('An alert about your own activity is reviewed by someone else.', 'SELF_APPROVAL', 403);
        }
        $a->update(['status' => $status, 'reviewed_by' => $status === 'open' ? null : $by->id, 'reviewed_at' => $status === 'open' ? null : now(), 'review_note' => $note ? mb_substr(trim($note), 0, 255) : null]);
        Audit::record('alert.review', 'control_alert', $a->id, null, ['status' => $status], $note);

        return $a;
    }
}
