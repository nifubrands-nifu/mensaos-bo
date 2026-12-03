<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\AuditEntry;
use App\Models\AuditEvidence;
use App\Models\AuthorizationLimit;
use App\Models\ControlAlert;
use App\Models\SodWaiver;
use App\Models\User;
use App\Services\AuthorityService;
use App\Services\ControlService;
use App\Services\EvidenceService;
use Illuminate\Http\Request;

/** Audit and internal controls: alerts, segregation of duties, authorisation limits, evidence and transaction history. */
class ControlController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly ControlService $svc, private readonly AuthorityService $authority, private readonly EvidenceService $evidence) {}

    public function show(Request $r)
    {
        $tab = in_array($r->query('tab'), ['alerts', 'sod', 'limits', 'evidence', 'history'], true) ? $r->query('tab') : 'alerts';
        $d = ['tab' => $tab, 'names' => User::pluck('name', 'id')];
        if ($tab === 'alerts') {
            $st = in_array($r->query('status'), ['open', 'reviewed', 'dismissed'], true) ? $r->query('status') : 'open';
            $d += ['alerts' => ControlAlert::where('status', $st)->orderByRaw("case severity when 'high' then 0 when 'medium' then 1 else 2 end")->orderByDesc('id')->limit(200)->get(), 'status' => $st, 'counts' => ControlAlert::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')];
        } elseif ($tab === 'sod') {
            $d += ['conflicts' => $this->svc->conflicts(), 'pairs' => ControlService::SOD, 'users' => User::where('is_active', true)->orderBy('name')->get()];
        } elseif ($tab === 'limits') {
            $d += ['limits' => AuthorizationLimit::orderBy('action')->orderBy('subject_type')->get(), 'actions' => AuthorityService::ACTIONS, 'roles' => \App\Models\Designation::orderBy('code')->pluck('code')->all() ?: array_keys(config('backoffice.roles')), 'users' => User::where('is_active', true)->orderBy('name')->get()];
        } elseif ($tab === 'evidence') {
            $q = AuditEvidence::orderByDesc('id');
            if ($r->filled('subject_type')) {
                $q->where('subject_type', $r->query('subject_type'));
            }
            if ($r->filled('subject_key')) {
                $q->where('subject_key', trim((string) $r->query('subject_key')));
            }
            $d += ['files' => $q->limit(200)->get(), 'subjects' => EvidenceService::SUBJECTS];
        } else {
            $type = trim((string) $r->query('type'));
            $id = trim((string) $r->query('id'));
            $d += ['type' => $type, 'id' => $id, 'trail' => $type !== '' && $id !== '' ? AuditEntry::with('actor')->where('entity_type', $type)->where('entity_id', $id)->orderBy('id')->limit(300)->get() : collect(), 'types' => AuditEntry::select('entity_type')->whereNotNull('entity_type')->distinct()->orderBy('entity_type')->pluck('entity_type')];
        }

        return view('controls.show', $d);
    }

    public function scan(Request $r)
    {
        return $this->guard(function () use ($r) {
            abort_unless($r->user()->allows('accounting.manage'), 403);
            $new = $this->svc->scan($r->input('from', now()->subDays(29)->toDateString()), $r->input('to', now()->toDateString()));

            return redirect()->route('controls.show')->with('ok', array_sum($new).' new alert(s).');
        });
    }

    public function review(Request $r, ControlAlert $alert)
    {
        return $this->guard(function () use ($r, $alert) {
            $this->svc->review($r->user(), $alert, (string) $r->input('status'), $r->input('note'));

            return back()->with('ok', 'Saved.');
        });
    }

    public function waive(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->waive($r->user(), User::findOrFail((int) $r->input('user_id')), (string) $r->input('pair'), (string) $r->input('reason'), $r->input('until'));

            return redirect()->route('controls.show', ['tab' => 'sod'])->with('ok', 'Conflict accepted and recorded.');
        });
    }

    public function unwaive(Request $r, SodWaiver $waiver)
    {
        return $this->guard(function () use ($r, $waiver) {
            $this->svc->unwaive($r->user(), $waiver);

            return back()->with('ok', 'Acceptance withdrawn.');
        });
    }

    public function saveLimit(Request $r)
    {
        return $this->guard(function () use ($r) {
            $type = (string) $r->input('subject_type');
            $this->authority->save($r->user(), (string) $r->input('action'), $type, (string) $r->input($type === 'user' ? 'user_key' : 'role_key'), $r->input('amount'));

            return redirect()->route('controls.show', ['tab' => 'limits'])->with('ok', 'Limit saved.');
        });
    }

    public function removeLimit(Request $r, AuthorizationLimit $limit)
    {
        return $this->guard(function () use ($r, $limit) {
            $this->authority->remove($r->user(), $limit);

            return back()->with('ok', 'Limit removed.');
        });
    }

    public function upload(Request $r)
    {
        return $this->guard(function () use ($r) {
            abort_unless($r->hasFile('file'), 422, 'Choose a file.');
            $e = $this->evidence->attach($r->user(), (string) $r->input('subject_type'), $r->input('subject_key'), (string) $r->input('title'), $r->file('file'));

            return redirect()->route('controls.show', ['tab' => 'evidence'])->with('ok', 'Attached. Fingerprint '.substr($e->sha256, 0, 12).'.');
        });
    }

    public function download(Request $r, AuditEvidence $evidence)
    {
        try {
            $bytes = $this->evidence->open($r->user(), $evidence);
        } catch (\App\Support\ApiError $e) {
            abort($e->status, $e->getMessage());
        }

        return response($bytes, 200, ['Content-Type' => $evidence->mime ?: 'application/octet-stream', 'Content-Disposition' => 'attachment; filename="'.str_replace(['"', "\r", "\n"], '', $evidence->original_name).'"', 'X-Content-Type-Options' => 'nosniff']);
    }
}
