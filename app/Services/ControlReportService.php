<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Audit and internal control reports. Delegated to by FinanceReportService. Money is in cents. */
class ControlReportService
{
    public const GROUP = ['controls' => 'Audit and internal controls'];

    public const TYPES = [
        'sod_conflicts' => ['Segregation of duties conflicts', 'People whose role holds two rights that should not sit together, and whether the conflict has been accepted (with the reason and who accepted it).', [], 'accounting.view', 'controls'],
        'sod_transactions' => ['Same-person transactions', 'Invoices, payment batches and purchase orders where one person was on both sides (entered and approved, prepared and paid).', ['from', 'to'], 'accounting.view', 'controls'],
        'authorization_limits' => ['Authorisation limits', 'The limits set on posting, approving and releasing money, per role and per person.', [], 'accounting.view', 'controls'],
        'alert_register' => ['Control alerts', 'Alerts raised by the suspicious-activity scan in the period, with their status, who reviewed them and what they found.', ['from', 'to'], 'accounting.view', 'controls'],
        'access_log' => ['Access log', 'Sign-ins, failed sign-ins and lock-outs in the period, with the address they came from.', ['from', 'to'], 'accounting.view', 'controls'],
        'user_activity' => ['User activity summary', 'For each person: how many recorded actions in the period, and how many were approvals, reversals, voids or changes to controls.', ['from', 'to'], 'accounting.view', 'controls'],
        'evidence_register' => ['Audit evidence register', 'Evidence files attached in the period: what they support, who attached them, size and fingerprint.', ['from', 'to'], 'accounting.view', 'controls'],
    ];

    private function range(array $p): array
    {
        $d = fn (string $k, string $def) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p[$k] ?? '')) && checkdate((int) substr($p[$k], 5, 2), (int) substr($p[$k], 8, 2), (int) substr($p[$k], 0, 4)) ? $p[$k] : $def;
        $from = $d('from', now()->subDays(29)->toDateString());
        $to = $d('to', now()->toDateString());
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => 'The start date is after the end date.']);
        }

        return [$from, $to];
    }

    public function run(User $u, string $type, array $p): array
    {
        return $this->{lcfirst(str_replace('_', '', ucwords($type, '_')))}($u, $p);
    }

    private function sodConflicts(User $u, array $p): array
    {
        $rows = [];
        foreach (app(ControlService::class)->conflicts() as $c) {
            $w = $c['waiver'];
            $rows[] = ['person' => $c['user']->name, 'role' => $c['user']->role, 'conflict' => $c['text'], 'rights' => $c['rights'], 'status' => $w ? 'Accepted' : 'Open', 'reason' => $w->reason ?? '', 'accepted_by' => $w ? (User::find($w->approved_by)->name ?? '') : '', 'until' => $w && $w->expires_on ? $w->expires_on->toDateString() : ''];
        }

        return ['columns' => ['person' => ['Person', 'text'], 'role' => ['Role', 'text'], 'conflict' => ['Conflict', 'text'], 'rights' => ['Rights', 'text'], 'status' => ['Status', 'text'], 'reason' => ['Reason accepted', 'text'], 'accepted_by' => ['Accepted by', 'text'], 'until' => ['Until', 'date']], 'rows' => $rows,
            'note' => 'Rights come from the role. Accept a conflict only with a compensating control, such as a second approver or a monthly review.'];
    }

    private function sodTransactions(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);

        return ['columns' => ['date' => ['Date', 'date'], 'what' => ['What', 'text'], 'ref' => ['Reference', 'text'], 'person' => ['Person', 'text'], 'amount' => ['Amount', 'money']], 'rows' => app(ControlService::class)->sameHands($from, $to),
            'note' => 'Allowed while "second approver" is off in Settings. Turn it on to refuse them.'];
    }

    private function authorizationLimits(User $u, array $p): array
    {
        $names = User::pluck('name', 'id');
        $rows = DB::table('authorization_limits')->orderBy('action')->orderBy('subject_type')->get()->map(fn ($l) => ['action' => AuthorityService::ACTIONS[$l->action] ?? $l->action, 'who' => $l->subject_type === 'role' ? 'Role: '.$l->subject_key : 'Person: '.($names[(int) $l->subject_key] ?? $l->subject_key), 'limit' => (int) $l->max_cents])->all();

        return ['columns' => ['action' => ['Action', 'text'], 'who' => ['Applies to', 'text'], 'limit' => ['Largest amount', 'money']], 'rows' => $rows, 'note' => 'A limit on a person beats a limit on their role. With no limit set, there is none.'];
    }

    private function alertRegister(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $names = User::pluck('name', 'id');
        $rows = DB::table('control_alerts')->whereDate('detected_at', '>=', $from)->whereDate('detected_at', '<=', $to)->orderByDesc('detected_at')->get()
            ->map(fn ($a) => ['date' => substr((string) $a->detected_at, 0, 10), 'severity' => ucfirst($a->severity), 'rule' => str_replace('_', ' ', $a->rule), 'summary' => $a->summary, 'status' => ucfirst($a->status), 'reviewer' => $a->reviewed_by ? ($names[$a->reviewed_by] ?? '') : '', 'finding' => (string) $a->review_note])->all();

        return ['columns' => ['date' => ['Detected', 'date'], 'severity' => ['Severity', 'text'], 'rule' => ['Rule', 'text'], 'summary' => ['What', 'text'], 'status' => ['Status', 'text'], 'reviewer' => ['Reviewed by', 'text'], 'finding' => ['Finding', 'text']], 'rows' => $rows, 'note' => ''];
    }

    private function accessLog(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $names = User::pluck('name', 'id');
        $rows = DB::table('audit_log')->where('action', 'like', 'auth.%')->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->orderByDesc('id')->limit(2000)->get(['created_at', 'action', 'actor_user_id', 'ip_address', 'after_json'])
            ->map(fn ($a) => ['at' => (string) $a->created_at, 'event' => str_replace('auth.', '', $a->action), 'person' => $a->actor_user_id ? ($names[$a->actor_user_id] ?? '#'.$a->actor_user_id) : '', 'ip' => (string) $a->ip_address, 'detail' => $a->after_json ? mb_substr((string) $a->after_json, 0, 120) : ''])->all();

        return ['columns' => ['at' => ['When', 'text'], 'event' => ['Event', 'text'], 'person' => ['Person', 'text'], 'ip' => ['Address', 'text'], 'detail' => ['Detail', 'text']], 'rows' => $rows, 'note' => 'Latest 2000 events. Failed sign-ins show no person, and the email entered is stored redacted.'];
    }

    private function userActivity(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $names = User::pluck('name', 'id');
        $risky = "(action like '%.approve' or action like '%.reverse' or action like '%.void' or action like 'period.%' or action like 'authority.%' or action like 'sod.%' or action like 'allocation.%' or action like 'budget.approve')";
        $rows = DB::table('audit_log')->whereNotNull('actor_user_id')->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->groupBy('actor_user_id')
            ->selectRaw("actor_user_id as u, count(*) as n, sum(case when $risky then 1 else 0 end) as r, max(created_at) as last")->orderByDesc('n')->get()
            ->map(fn ($r) => ['person' => $names[$r->u] ?? '#'.$r->u, 'actions' => (int) $r->n, 'sensitive' => (int) $r->r, 'last' => (string) $r->last])->all();

        return ['columns' => ['person' => ['Person', 'text'], 'actions' => ['Recorded actions', 'qty'], 'sensitive' => ['Approvals, reversals, voids, controls', 'qty'], 'last' => ['Last action', 'text']], 'rows' => $rows, 'note' => ''];
    }

    private function evidenceRegister(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $names = User::pluck('name', 'id');
        $rows = DB::table('audit_evidence')->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->orderByDesc('id')->get()
            ->map(fn ($e) => ['date' => substr((string) $e->created_at, 0, 10), 'for' => (EvidenceService::SUBJECTS[$e->subject_type] ?? $e->subject_type).($e->subject_key ? ' '.$e->subject_key : ''), 'title' => $e->title, 'file' => $e->original_name, 'size' => (int) $e->size_bytes, 'by' => $names[$e->uploaded_by] ?? '', 'sha' => substr($e->sha256, 0, 16)])->all();

        return ['columns' => ['date' => ['Attached', 'date'], 'for' => ['Supports', 'text'], 'title' => ['Title', 'text'], 'file' => ['File', 'text'], 'size' => ['Bytes', 'qty'], 'by' => ['Attached by', 'text'], 'sha' => ['Fingerprint (SHA-256, start)', 'text']], 'rows' => $rows, 'note' => ''];
    }
}
