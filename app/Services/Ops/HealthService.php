<?php

namespace App\Services\Ops;

use App\Models\BackupRecord;
use App\Models\ConfigPackage;
use App\Models\Integration;
use App\Models\IntegrationEvent;
use App\Models\PosEvent;
use App\Models\Site;
use App\Models\Terminal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Service health in one place. Each check answers ok / warn / fail with a plain sentence; every warn or fail is also an alert.
 * Thresholds come from config('backoffice.ops'). Checks never throw: a check that cannot run reports "fail" with the reason.
 */
class HealthService
{
    /** @return array{status: string, checks: list<array<string, mixed>>, alerts: list<array<string, mixed>>, sites: list<array<string, mixed>>, at: string} */
    public function report(): array
    {
        $checks = [];
        foreach (['app', 'database', 'migrations', 'queue', 'sync', 'terminals', 'integrations', 'backups', 'data', 'storage'] as $k) {
            try {
                $checks[] = ['key' => $k] + $this->{'check_'.$k}();
            } catch (Throwable $e) {
                $checks[] = ['key' => $k, 'title' => ucfirst($k), 'status' => 'fail', 'detail' => 'The check could not run: '.Redactor::text($e->getMessage())];
            }
        }
        $alerts = array_values(array_filter($checks, fn ($c) => $c['status'] !== 'ok'));
        $worst = in_array('fail', array_column($checks, 'status'), true) ? 'fail' : ($alerts ? 'warn' : 'ok');

        return ['status' => $worst, 'checks' => $checks, 'alerts' => $alerts, 'sites' => $this->sites(), 'at' => now()->toIso8601String()];
    }

    private function c(string $title, string $status, string $detail, array $extra = []): array
    {
        return ['title' => $title, 'status' => $status, 'detail' => $detail] + $extra;
    }

    private function check_app(): array
    {
        $live = ConfigPackage::latestPublished(true);

        return $this->c('Application', 'ok', 'Release '.config('backoffice.ops.version').', Laravel '.app()->version().', PHP '.PHP_VERSION.'. Live configuration version: '.($live ? $live->version : 'none yet').'.');
    }

    private function check_database(): array
    {
        DB::select('select 1');

        return $this->c('Database', 'ok', 'Reachable ('.DB::getDriverName().').');
    }

    private function check_migrations(): array
    {
        $files = collect(glob(database_path('migrations/*.php')))->map(fn ($f) => basename($f, '.php'));
        $ran = Schema::hasTable('migrations') ? DB::table('migrations')->pluck('migration') : collect();
        $pending = $files->diff($ran);

        return $pending->isEmpty() ? $this->c('Migrations', 'ok', 'All '.$files->count().' migrations have run.')
            : $this->c('Migrations', 'fail', $pending->count().' migration(s) have not run: '.$pending->take(3)->implode(', ').($pending->count() > 3 ? '…' : '').'. Ask your administrator to finish the update.');
    }

    private function check_queue(): array
    {
        if (config('queue.default') === 'sync') {
            return $this->c('Queue', 'ok', 'Jobs run immediately (sync driver), so there is no backlog.');
        }
        $jobs = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $warn = (int) config('backoffice.ops.queue_backlog_warn');
        $s = $failed > 0 || $jobs >= $warn ? 'warn' : 'ok';

        return $this->c('Queue', $s, $jobs.' waiting, '.$failed.' failed.'.($s === 'warn' ? ' Check that a worker is running and look at the failed jobs.' : ''), ['jobs' => $jobs, 'failed' => $failed]);
    }

    private function check_sync(): array
    {
        $last = PosEvent::max('received_at');
        $failed = PosEvent::where('status', 'failed')->count();
        $s = $failed > 0 ? 'warn' : 'ok';

        return $this->c('Sync from tills', $s, ($last ? 'Last event received '.\Illuminate\Support\Carbon::parse($last)->diffForHumans().'.' : 'No events received yet.').($failed ? ' '.$failed.' event(s) failed to process and need a look.' : ''), ['failed' => $failed]);
    }

    private function check_terminals(): array
    {
        $stale = now()->subMinutes((int) config('backoffice.ops.terminal_stale_minutes'));
        $rows = Terminal::all();
        $quiet = $rows->filter(fn ($t) => ! $t->last_seen_at || $t->last_seen_at->lt($stale));
        $backlog = $rows->filter(fn ($t) => $t->pending_events >= (int) config('backoffice.ops.terminal_backlog'));
        $s = $quiet->isNotEmpty() || $backlog->isNotEmpty() ? 'warn' : 'ok';
        $parts = [];
        if ($quiet->isNotEmpty()) {
            $parts[] = $quiet->count().' terminal(s) not seen for '.config('backoffice.ops.terminal_stale_minutes').' minutes';
        }
        if ($backlog->isNotEmpty()) {
            $parts[] = $backlog->count().' with a large unsent backlog';
        }

        return $this->c('Terminals', $s, $rows->isEmpty() ? 'No terminal has connected yet.' : ($parts ? implode('; ', $parts).'.' : $rows->count().' terminal(s), all recently seen.'));
    }

    private function check_integrations(): array
    {
        $issues = [];
        $fail = false;
        foreach (Integration::where('status', 'enabled')->get() as $i) {
            if ($i->last_test_ok === false) {
                $issues[] = $i->name.': last test failed';
            } elseif ($i->tested_hash !== app(IntegrationService::class)->hash($i)) {
                $issues[] = $i->name.': changed since its last test';
            }
        }
        $stale = now()->subMinutes((int) config('backoffice.ops.pending_stale_minutes'));
        $unknown = IntegrationEvent::where('status', 'unknown')->count() + IntegrationEvent::where('status', 'pending')->where('created_at', '<', $stale)->count();
        $failed = IntegrationEvent::where('status', 'failed')->where('created_at', '>=', now()->subDay())->count();
        if ($unknown) {
            $issues[] = $unknown.' call(s) with an unknown outcome to reconcile';
            $fail = true;
        }
        if ($failed) {
            $issues[] = $failed.' failed call(s) in the last day';
        }

        return $this->c('Integrations', $issues ? ($fail ? 'fail' : 'warn') : 'ok', $issues ? implode('; ', $issues).'.' : (Integration::where('status', 'enabled')->count().' enabled, none with problems.'));
    }

    private function check_backups(): array
    {
        $good = BackupRecord::where('status', 'ok')->whereNull('pruned_at')->orderByDesc('id')->first();
        if (! $good) {
            return $this->c('Backups', 'fail', 'There is no good backup. Create one now.');
        }
        $age = $good->created_at->diffInHours(now());
        $rpo = (int) config('backoffice.ops.backup_rpo_hours');
        if ($age > $rpo) {
            return $this->c('Backups', 'fail', 'The newest good backup is '.$age.' hours old (the target is '.$rpo.').');
        }
        $notes = [];
        $s = 'ok';
        if (config('backoffice.ops.backup_offsite_disk') && $good->offsite_ok !== true) {
            $s = 'warn';
            $notes[] = 'the newest backup has no off-site copy';
        } elseif (! config('backoffice.ops.backup_offsite_disk')) {
            $s = 'warn';
            $notes[] = 'no off-site copy is configured';
        }
        $drill = BackupRecord::where('verified_ok', true)->orderByDesc('verified_at')->first();
        $days = (int) config('backoffice.ops.restore_drill_days');
        if (! $drill || $drill->verified_at->lt(now()->subDays($days))) {
            $s = 'warn';
            $notes[] = 'no restore test in the last '.$days.' days (a backup that was never restored is not proof)';
        }

        return $this->c('Backups', $s, 'Newest good backup '.$age.' hour(s) ago'.($notes ? '; '.implode('; ', $notes) : '').'.');
    }

    private function check_data(): array
    {
        $last = \App\Models\Setting::get('reconcile_last');
        if (! is_array($last) || empty($last['at'])) {
            return $this->c('Data checks', 'warn', 'The reconciliation checks have never run. Open System → Data checks and run them.');
        }
        $age = \Illuminate\Support\Carbon::parse($last['at'])->diffInHours(now());
        if ($last['status'] === 'fail') {
            return $this->c('Data checks', 'fail', 'The last run found problems in: '.implode(', ', (array) ($last['failed'] ?? [])).'. See System → Data checks.');
        }
        if ($age > 48) {
            return $this->c('Data checks', 'warn', 'The last run was '.$age.' hours ago.');
        }

        return $this->c('Data checks', $last['status'] === 'warn' ? 'warn' : 'ok', 'Last run '.$age.' hour(s) ago: '.($last['status'] === 'warn' ? 'warnings in '.implode(', ', (array) ($last['warned'] ?? [])).'.' : 'all figures reconcile.'));
    }

    private function check_storage(): array
    {
        $path = storage_path();
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if (! $free || ! $total) {
            return $this->c('Storage', 'warn', 'The free space could not be read.');
        }
        $pct = round($free / $total * 100, 1);
        $s = $pct < (float) config('backoffice.ops.disk_free_fail_percent') ? 'fail' : ($pct < (float) config('backoffice.ops.disk_free_warn_percent') ? 'warn' : 'ok');

        return $this->c('Storage', $s, $pct.'% free ('.round($free / 1073741824, 1).' GB).');
    }

    /** One row per site: when it last connected, the configuration version it runs against the live one, and its backlog. */
    private function sites(): array
    {
        $live = ConfigPackage::latestPublished(true)?->version;
        $stale = now()->subMinutes((int) config('backoffice.ops.terminal_stale_minutes'));
        $out = [];
        foreach (Site::where('is_active', true)->orderBy('name')->get() as $s) {
            $t = Terminal::where('site_id', $s->id)->get();
            $versions = $t->pluck('active_version')->filter()->unique()->sort()->values()->all();
            $seen = $t->max('last_seen_at');
            $out[] = ['site' => $s->name, 'code' => $s->code, 'terminals' => $t->count(), 'last_seen' => $seen ? \Illuminate\Support\Carbon::parse($seen)->toIso8601String() : null,
                'stale' => ! $seen || \Illuminate\Support\Carbon::parse($seen)->lt($stale), 'versions' => $versions, 'behind' => $live !== null && $versions && min($versions) < $live, 'live' => $live,
                'backlog' => (int) $t->sum('pending_events'), 'apps' => $t->pluck('app_version')->filter()->unique()->values()->all()];
        }

        return $out;
    }
}
