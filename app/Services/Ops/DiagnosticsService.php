<?php

namespace App\Services\Ops;

use App\Models\AuditEntry;
use App\Models\Integration;
use App\Models\IntegrationEvent;
use App\Models\Setting;
use App\Models\Terminal;
use App\Models\User;
use App\Services\Audit;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * Searchable, redacted view of what happened (audit trail, integration calls, application log) by correlation id or text,
 * and a sanitized support bundle. Nothing here returns a credential, a card number or a full email address.
 */
class DiagnosticsService
{
    private const LOG_TAIL_BYTES = 1_500_000;

    /** @return list<array{at: string, source: string, correlation: ?string, what: string, detail: string}> */
    public function search(User $by, ?string $correlation, ?string $text, int $limit = 100): array
    {
        if (! $by->allows('ops.view')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $correlation = $correlation !== null ? preg_replace('/[^A-Za-z0-9._-]/', '', mb_substr($correlation, 0, 40)) : null;
        $text = $text !== null ? mb_substr(trim($text), 0, 80) : null;
        $like = $text ? '%'.addcslashes($text, '%_\\').'%' : null;
        $out = [];

        $a = AuditEntry::query()->when($correlation, fn ($q) => $q->where('correlation_id', $correlation))
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('action', 'like', $like)->orWhere('reason', 'like', $like)->orWhere('entity_id', 'like', $like)))->orderByDesc('id')->limit($limit)->get();
        foreach ($a as $e) {
            $out[] = ['at' => (string) $e->created_at, 'source' => 'audit', 'correlation' => $e->correlation_id, 'what' => $e->action, 'detail' => Redactor::text(trim(($e->entity_type ? $e->entity_type.' '.$e->entity_id : '').' '.$e->reason))];
        }
        $names = Integration::pluck('name', 'id');
        $ev = IntegrationEvent::query()->when($correlation, fn ($q) => $q->where('correlation_id', $correlation))
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('action', 'like', $like)->orWhere('message', 'like', $like)->orWhere('external_ref', 'like', $like)->orWhere('error_code', 'like', $like)))->orderByDesc('id')->limit($limit)->get();
        foreach ($ev as $e) {
            $out[] = ['at' => (string) $e->created_at, 'source' => 'integration', 'correlation' => $e->correlation_id, 'what' => ($names[$e->integration_id] ?? '#'.$e->integration_id).' · '.$e->action.' · '.$e->status,
                'detail' => Redactor::text(trim(($e->external_ref ? 'ref '.$e->external_ref.' ' : '').$e->message))];
        }
        foreach ($this->logLines($correlation, $text, $limit) as $l) {
            $out[] = $l;
        }
        usort($out, fn ($x, $y) => strcmp($y['at'], $x['at']));

        return array_slice($out, 0, $limit);
    }

    /** Recent error lines of the application log, redacted. */
    private function logLines(?string $correlation, ?string $text, int $limit): array
    {
        $file = storage_path('logs/laravel.log');
        if (! is_file($file) || (! $correlation && ! $text)) {
            return [];
        }
        $size = filesize($file);
        $fh = fopen($file, 'rb');
        fseek($fh, max(0, $size - self::LOG_TAIL_BYTES));
        $data = (string) stream_get_contents($fh);
        fclose($fh);
        $out = [];
        foreach (array_reverse(explode("\n", $data)) as $line) {
            if (! preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]\s+\S+\.(\w+):\s*(.*)$/', $line, $m)) {
                continue;
            }
            if (($correlation && stripos($line, $correlation) === false) || ($text && stripos($line, $text) === false)) {
                continue;
            }
            $out[] = ['at' => $m[1], 'source' => 'log', 'correlation' => $correlation, 'what' => strtolower($m[2]), 'detail' => mb_substr(Redactor::text($m[3]), 0, 300)];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** Versions, health, queue summary, integrations (no credentials), terminals and recent errors. Safe to send to support. */
    public function bundle(User $by): array
    {
        if (! $by->allows('ops.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $health = app(HealthService::class)->report();
        $b = [
            'generated_at' => now()->toIso8601String(),
            'versions' => ['release' => config('backoffice.ops.version'), 'laravel' => app()->version(), 'php' => PHP_VERSION, 'database' => DB::getDriverName(), 'environment' => app()->environment()],
            'health' => ['status' => $health['status'], 'checks' => array_map(fn ($c) => ['check' => $c['title'], 'status' => $c['status'], 'detail' => $c['detail']], $health['checks'])],
            'sites' => $health['sites'],
            'queue' => ['driver' => config('queue.default'), 'waiting' => \Illuminate\Support\Facades\Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0, 'failed' => \Illuminate\Support\Facades\Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0],
            'integrations' => Integration::orderBy('code')->get()->map(fn ($i) => ['code' => $i->code, 'adapter' => $i->adapter, 'environment' => $i->environment, 'status' => $i->status, 'last_test_ok' => $i->last_test_ok, 'last_test_at' => $i->last_test_at?->toIso8601String(),
                'calls' => IntegrationEvent::where('integration_id', $i->id)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status')->all()])->all(),
            'terminals' => Terminal::orderBy('site_id')->get()->map(fn ($t) => ['site_id' => $t->site_id, 'code' => $t->code, 'app_version' => $t->app_version, 'config_version' => $t->active_version, 'pending_events' => $t->pending_events, 'last_seen' => $t->last_seen_at?->toIso8601String()])->all(),
            'settings' => ['require_second_approver' => Setting::get('require_second_approver')],
            'recent_errors' => array_map(fn ($l) => $l['at'].' '.$l['what'].' '.$l['detail'], array_slice($this->recentErrors(), 0, 25)),
        ];
        Audit::record('diagnostics.bundle', 'bundle', null, null, null, null, null, $by->id);

        return Redactor::clean($b);
    }

    private function recentErrors(): array
    {
        $file = storage_path('logs/laravel.log');
        if (! is_file($file)) {
            return [];
        }
        $fh = fopen($file, 'rb');
        fseek($fh, max(0, filesize($file) - 500_000));
        $data = (string) stream_get_contents($fh);
        fclose($fh);
        $out = [];
        foreach (array_reverse(explode("\n", $data)) as $line) {
            if (preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]\s+\S+\.(ERROR|CRITICAL|ALERT|EMERGENCY):\s*(.*)$/', $line, $m)) {
                $out[] = ['at' => $m[1], 'what' => strtolower($m[2]), 'detail' => mb_substr(Redactor::text($m[3]), 0, 300)];
            }
        }

        return $out;
    }
}
