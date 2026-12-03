<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\BackupRecord;
use App\Models\Setting;
use App\Services\Audit;
use App\Services\Ops\BackupService;
use App\Services\Ops\DiagnosticsService;
use App\Services\Ops\HealthService;
use Illuminate\Http\Request;

/** Service health, backups and recovery, diagnostics and the maintenance notice. */
class OperationsController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly HealthService $health, private readonly BackupService $backups, private readonly DiagnosticsService $diag) {}

    private function done(string $message, callable $fn)
    {
        return $this->guard(function () use ($message, $fn) {
            $fn();

            return back()->with('ok', $message);
        });
    }

    public function health(Request $r)
    {
        $report = $this->health->report();
        if ($r->wantsJson()) {
            return response()->json($report);
        }

        return view('ops.health', ['r' => $report, 'notice' => Setting::get('maintenance_notice'), 'canManage' => $r->user()->allows('ops.manage')]);
    }

    public function backups(Request $r)
    {
        return view('ops.backups', ['rows' => BackupRecord::orderByDesc('id')->limit(60)->get(), 'can' => $r->user()->allows('ops.manage'), 'offsite' => (bool) config('backoffice.ops.backup_offsite_disk'),
            'cfg' => config('backoffice.ops')]);
    }

    public function backupCreate(Request $r)
    {
        return $this->guard(function () use ($r) {
            $rec = $this->backups->create($r->user());

            return back()->with($rec->status === 'ok' ? 'ok' : 'warn', 'Backup '.$rec->status.': '.$rec->message);
        });
    }

    public function backupVerify(Request $r, BackupRecord $backup)
    {
        return $this->guard(function () use ($r, $backup) {
            $rec = $this->backups->verify($r->user(), $backup);

            return back()->with($rec->verified_ok ? 'ok' : 'warn', $rec->verified_message);
        });
    }

    public function backupDrill(Request $r, BackupRecord $backup)
    {
        return $this->guard(function () use ($r, $backup) {
            $rec = $this->backups->restoreDrill($r->user(), $backup);

            return back()->with($rec->verified_ok ? 'ok' : 'warn', $rec->verified_message);
        });
    }

    public function backupPrune(Request $r)
    {
        return $this->guard(function () use ($r) {
            $n = $this->backups->prune($r->user());

            return back()->with('ok', $n.' old backup(s) removed.');
        });
    }

    public function diagnostics(Request $r)
    {
        $c = $r->filled('correlation') ? (string) $r->input('correlation') : null;
        $q = $r->filled('q') ? (string) $r->input('q') : null;

        return view('ops.diagnostics', ['rows' => ($c || $q) ? $this->diag->search($r->user(), $c, $q) : [], 'c' => $c, 'q' => $q, 'canManage' => $r->user()->allows('ops.manage')]);
    }

    public function bundle(Request $r)
    {
        $b = $this->diag->bundle($r->user());

        return response()->json($b, 200, ['Content-Disposition' => 'attachment; filename="support-bundle-'.now()->format('Ymd-His').'.json"'], JSON_PRETTY_PRINT);
    }

    public function data(Request $r)
    {
        return view('ops.data', ['last' => Setting::get('reconcile_last'), 'result' => session('reconcile'), 'can' => $r->user()->allows('ops.manage')]);
    }

    public function dataRun(Request $r)
    {
        $res = app(\App\Services\Ops\ReconciliationService::class)->run();
        Audit::record('data.reconciled', 'reconcile', null, null, ['status' => $res['status']]);

        return back()->with('reconcile', $res);
    }

    public function goLive(Request $r)
    {
        return view('ops.golive', ['s' => app(\App\Services\Ops\GoLiveService::class)->status(), 'can' => $r->user()->allows('ops.manage'), 'users' => \App\Models\User::pluck('name', 'id')]);
    }

    private function gl(): \App\Services\Ops\GoLiveService
    {
        return app(\App\Services\Ops\GoLiveService::class);
    }

    public function goLiveSign(Request $r)
    {
        return $this->done('Signed.', fn () => $this->gl()->sign($r->user(), (string) $r->input('item'), (string) $r->input('note')));
    }

    public function goLiveUnsign(Request $r)
    {
        return $this->done('Sign-off removed.', fn () => $this->gl()->unsign($r->user(), (string) $r->input('item'), (string) $r->input('reason')));
    }

    public function goLiveDefect(Request $r)
    {
        return $this->done('Defect recorded.', fn () => $this->gl()->reportDefect($r->user(), (string) $r->input('title'), (string) $r->input('severity'), $r->input('detail')));
    }

    public function goLiveClose(Request $r, \App\Models\GoliveDefect $defect)
    {
        return $this->done('Defect closed.', fn () => $this->gl()->closeDefect($r->user(), $defect, (string) $r->input('how'), (string) $r->input('resolution')));
    }

    public function goLiveApprove(Request $r)
    {
        return $this->done('Go-live approved.', fn () => $this->gl()->approve($r->user()));
    }

    public function goLiveWithdraw(Request $r)
    {
        return $this->done('Approval withdrawn.', fn () => $this->gl()->withdraw($r->user(), (string) $r->input('reason')));
    }

    public function notice(Request $r)
    {
        return $this->done('Notice saved.', function () use ($r) {
            $v = trim((string) $r->input('notice'));
            $v = mb_strlen($v) > 300 ? mb_substr($v, 0, 300) : $v;
            Setting::put('maintenance_notice', $v === '' ? null : $v);
            Audit::record('maintenance.notice', 'setting', 'maintenance_notice', null, ['notice' => $v === '' ? null : $v]);
        });
    }
}
