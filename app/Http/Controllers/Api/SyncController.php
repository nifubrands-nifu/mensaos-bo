<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ConfigPackage;
use App\Models\PackageAck;
use App\Models\Site;
use App\Models\Terminal;
use App\Services\Audit;
use App\Services\Ingestor;
use App\Services\PackageService;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The contract with the POS (docs/SYNC_CONTRACT.md). The POS always initiates: it pulls configuration and pushes its journal. */
class SyncController extends Controller
{
    public function __construct(private readonly PackageService $packages, private readonly Ingestor $ingestor) {}

    private function site(Request $r): Site
    {
        return $r->attributes->get('site');
    }

    private function seen(Site $site, ?string $terminal, array $extra = []): void
    {
        $site->forceFill(['last_seen_at' => now()] + array_filter(['app_version' => $extra['app_version'] ?? null, 'active_version' => $extra['active_version'] ?? null], fn ($v) => $v !== null))->save();
        if ($terminal) {
            $was = Terminal::where('site_id', $site->id)->where('code', $terminal)->first();
            $back = ! $was || ! $was->isOnline();   // first contact, or back after silence: start the "online since" clock
            Terminal::updateOrCreate(['site_id' => $site->id, 'code' => $terminal], ['last_seen_at' => now()] + ($back ? ['online_since' => now()] : []) + array_filter([
                'app_version' => $extra['app_version'] ?? null, 'active_version' => $extra['active_version'] ?? null, 'pending_events' => $extra['pending_events'] ?? null,
                'last_pull_at' => $extra['last_pull_at'] ?? null, 'last_push_at' => $extra['last_push_at'] ?? null, 'ip' => $extra['ip'] ?? null,
            ] + (array_key_exists('last_error', $extra) ? ['last_error' => $extra['last_error'] !== null ? mb_substr((string) $extra['last_error'], 0, 250) : null] : []), fn ($v) => $v !== null));
        }
    }

    /** GET config?have=<version>: the latest published package for this site, or "up to date". */
    public function config(Request $r): JsonResponse
    {
        $site = $this->site($r);
        $this->seen($site, $r->query('terminal'));
        \App\Services\AutoPublisher::maybe();   // changes that bypass the usual hooks (recipes, logos) still go out within seconds
        $pkg = ConfigPackage::latestPublished();
        if (! $pkg) {
            return response()->json(['ok' => true, 'version' => null, 'up_to_date' => true, 'message' => 'Nothing has been published yet.']);
        }
        if ($r->query('have') !== null && (int) $r->query('have') === $pkg->version) {
            return response()->json(['ok' => true, 'version' => $pkg->version, 'up_to_date' => true]);
        }

        return response()->json(['ok' => true, 'up_to_date' => false] + $this->packages->renderFor($site, $pkg));
    }

    /** GET commands?terminal=: test prints asked for in Back Office that this till must run (a command no till has finished in two minutes is offered again). */
    public function commands(Request $r): JsonResponse
    {
        $site = $this->site($r);
        $t = (string) $r->query('terminal');
        $rows = \Illuminate\Support\Facades\DB::table('device_commands')->where('site_id', $site->id)->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('terminal')->orWhere('terminal', $t))
            ->where(fn ($q) => $q->whereNull('delivered_at')->orWhere('delivered_at', '<', now()->subMinutes(2)))->orderBy('id')->limit(10)->get();
        \Illuminate\Support\Facades\DB::table('device_commands')->whereIn('id', $rows->pluck('id'))->update(['delivered_at' => now()]);

        return response()->json(['ok' => true, 'commands' => $rows->map(fn ($c) => ['id' => $c->id, 'device' => $c->device_code, 'command' => $c->command])->values()]);
    }

    /** POST commands/{id}/result {ok, message} */
    public function commandResult(Request $r, int $id): JsonResponse
    {
        $site = $this->site($r);
        $r->validate(['ok' => 'required|boolean', 'message' => 'nullable|string|max:250']);
        $n = \Illuminate\Support\Facades\DB::table('device_commands')->where('id', $id)->where('site_id', $site->id)->where('status', 'pending')
            ->update(['status' => $r->boolean('ok') ? 'done' : 'failed', 'result' => mb_substr((string) $r->input('message'), 0, 250), 'finished_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true, 'recorded' => $n > 0]);
    }

    /** GET staff?have=<checksum>: who may sign in at this site (hashed PINs, permission codes). Revoked people are listed with is_active false. */
    public function staff(Request $r): JsonResponse
    {
        $site = $this->site($r);
        $this->seen($site, $r->query('terminal'));
        $feed = app(\App\Services\HrService::class)->feedFor($site);
        if ($r->query('have') !== null && hash_equals($feed['checksum'], (string) $r->query('have'))) {
            return response()->json(['ok' => true, 'up_to_date' => true, 'checksum' => $feed['checksum']]);
        }

        return response()->json(['ok' => true, 'up_to_date' => false, 'checksum' => $feed['checksum'], 'staff' => $feed['staff'], 'permission_catalog' => \App\Services\PosPermissions::catalog(), 'server_time' => now()->toIso8601String()]);
    }

    /** POST ack {terminal, version, result: applied|failed, error?} */
    public function ack(Request $r): JsonResponse
    {
        $in = $r->validate(['terminal' => ['nullable', 'string', 'max:40'], 'version' => ['required', 'integer'], 'result' => ['required', 'in:applied,failed'], 'error' => ['nullable', 'string', 'max:255']]);
        $site = $this->site($r);
        $pkg = ConfigPackage::where('version', $in['version'])->whereIn('status', ['published', 'superseded'])->first() ?? throw new ApiError('That version was never published.', 'UNKNOWN_VERSION', 404);
        PackageAck::updateOrCreate(['package_id' => $pkg->id, 'site_id' => $site->id, 'terminal_code' => $in['terminal'] ?? ''],
            ['result' => $in['result'], 'error' => $in['result'] === 'failed' ? ($in['error'] ?? 'Unknown error') : null, 'applied_at' => now()]);
        $this->seen($site, $in['terminal'] ?? null, $in['result'] === 'applied' ? ['active_version' => $pkg->version] : []);
        if ($in['result'] === 'failed') {
            Audit::record('package.apply_failed', 'package', $pkg->version, null, ['site' => $site->code, 'terminal' => $in['terminal'] ?? null, 'error' => $in['error'] ?? null], null, $site->id);
        }

        return response()->json(['ok' => true]);
    }

    /** POST events {terminal, events:[{event_id, type, occurred_at, payload}]} */
    public function events(Request $r): JsonResponse
    {
        $in = $r->validate(['terminal' => ['nullable', 'string', 'max:40'], 'events' => ['required', 'array', 'min:1']]);
        $site = $this->site($r);
        $res = $this->ingestor->ingest($site, (string) ($in['terminal'] ?? ''), $in['events']);
        $this->seen($site, $in['terminal'] ?? null);

        return response()->json(['ok' => true] + $res);
    }

    /**
     * POST menu {terminal, fingerprint, catalog}: the till's menu (checked for changes every 2 seconds, sent only when it changed). Whatever the
     * Back Office does not have yet (categories, items, price lists, prices) is added, so a dish created on the till shows up here; what is already
     * here is left alone, so a Back Office edit is never overwritten from the till. Done as the first active owner and audited.
     */
    public function menu(Request $r, \App\Services\CatalogImport $import): JsonResponse
    {
        $site = $this->site($r);
        $catalog = $r->input('catalog');
        if (! is_array($catalog)) {
            return response()->json(['ok' => false, 'error' => 'No catalog in the request.'], 422);
        }
        $fp = (string) $r->input('fingerprint', '');
        $key = 'menu_fp.'.$site->id;
        if ($fp !== '' && \App\Models\Setting::get($key) === $fp) {
            return response()->json(['ok' => true, 'created' => 0, 'unchanged' => true]);
        }
        $actor = \App\Models\User::where('role', 'owner')->where('is_active', true)->orderBy('id')->first();
        if (! $actor) {
            return response()->json(['ok' => false, 'error' => 'The back office has no active owner to record the menu import under.'], 409);
        }
        try {
            $res = $import->run($actor, $catalog);
        } catch (ApiError $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], $e->status);
        }
        $fp !== '' && \App\Models\Setting::put($key, $fp);
        $this->seen($site, (string) $r->input('terminal') ?: null);

        return response()->json(['ok' => true, 'created' => (int) array_sum($res['created']), 'skipped' => count($res['skipped'])]);
    }

    /** POST heartbeat {terminal, app_version, active_version, pending_events} */
    /** Smart Ops: the till's live floor. Only the latest is kept; an old one is worth nothing. */
    public function live(Request $r): JsonResponse
    {
        $site = $this->site($r);
        $body = $r->json()->all();
        $terminal = mb_substr((string) ($body['terminal'] ?? 'main'), 0, 40);
        $raw = json_encode($body);
        if (strlen((string) $raw) > 1_500_000) {
            throw new \App\Support\ApiError('That snapshot is too large.', 'PAYLOAD_TOO_LARGE', 413);
        }
        \Illuminate\Support\Facades\DB::table('smart_ops_snapshots')->updateOrInsert(['site_id' => $site->id, 'terminal' => $terminal], ['payload' => $raw, 'captured_at' => now(), 'updated_at' => now(), 'created_at' => now()]);
        $this->seen($site, $terminal);

        return response()->json(['ok' => true]);
    }

    public function heartbeat(Request $r): JsonResponse
    {
        $in = $r->validate(['terminal' => ['required', 'string', 'max:40'], 'app_version' => ['nullable', 'string', 'max:40'], 'active_version' => ['nullable', 'integer'], 'pending_events' => ['nullable', 'integer', 'min:0'],
            'last_pull_at' => ['nullable', 'date'], 'last_push_at' => ['nullable', 'date'], 'last_error' => ['nullable', 'string', 'max:500']]);
        $site = $this->site($r);
        $this->seen($site, $in['terminal'], $in + ['ip' => $r->ip()]);
        if (is_array($live = $r->input('live'))) {   // Smart Control: the till's live picture, replaced on each change
            $json = json_encode($live);
            if ($json !== false && strlen($json) < 600000) {
                \Illuminate\Support\Facades\DB::table('site_live_snapshots')->updateOrInsert(['site_id' => $site->id], ['terminal' => $in['terminal'], 'payload' => $json, 'received_at' => now()]);
            }
        }
        $pkg = ConfigPackage::latestPublished();
        // A "Force sync" pressed in the Back Office rides back on the next heartbeat; every till of the site sees it once, then it clears.
        $force = (bool) $site->force_sync_requested_at;
        if ($force) {
            $site->forceFill(['force_sync_requested_at' => null])->save();
        }

        return response()->json(['ok' => true, 'force_sync' => $force, 'versions' => ['pos' => \App\Services\VersionInfo::compare('pos', $in['app_version'] ?? null)], 'license' => \App\Services\LicenseGate::forTills(), 'till_writeoffs' => $this->tillWriteoffs($site), 'till_reinstates' => $this->tillReinstates($site), 'latest_version' => $pkg?->version, 'marks' => $this->marks($site, $pkg?->version), 'server_time' => now()->toIso8601String(), 'api_version' => config('backoffice.sync.api_version')]);
    }

    /**
     * What a till compares to know whether anything changed since it last downloaded: the published settings version, the staff list, device commands, new web
     * orders and bookings. Cheap on purpose (a few indexed lookups), so a till can ask every couple of seconds and only download when a mark moved.
     *
     * @return array<string, mixed>
     */
    private function marks($site, ?int $version): array
    {
        $q = fn (string $table, string $col = 'updated_at') => \Illuminate\Support\Facades\Schema::hasTable($table) ? \Illuminate\Support\Facades\DB::table($table) : null;
        $users = $q('users');
        $cmd = $q('device_commands');
        $web = $q('online_orders');
        $bk = $q('reservations');

        return [
            'config' => $version,
            'staff' => $users ? md5($users->count().'|'.$users->max('updated_at')) : null,
            'commands' => $cmd ? (clone $cmd)->where('site_id', $site->id)->where('status', 'pending')->count() : 0,
            'orders' => $web ? (clone $web)->where('site_id', $site->id)->where('status', 'new')->count().'|'.(clone $web)->where('site_id', $site->id)->max('updated_at') : null,
            'bookings' => $bk && \Illuminate\Support\Facades\Schema::hasColumn('reservations', 'site_id') ? md5((clone $bk)->where('site_id', $site->id)->count().'|'.(clone $bk)->where('site_id', $site->id)->max('updated_at')) : null,
        ];
    }

    /**
     * Cash shortages a manager wrote off (or put on someone other than the cashier) in the last 60 days. The till clears them from the cashier's staff
     * account once each: it recognises one it has already applied by its id.
     *
     * @return list<array{id: int, pos_shift_id: int, amount_cents: int, outcome: string}>
     */
    private function tillWriteoffs($site): array
    {
        return \App\Models\ShiftReconciliation::join('shifts', 'shifts.id', '=', 'shift_reconciliations.shift_id')->where('shifts.site_id', $site->id)->where('shift_reconciliations.kind', 'cash')->where('shift_reconciliations.till_reverse', true)
            ->where('shift_reconciliations.decided_at', '>=', now()->subDays(60))->get(['shift_reconciliations.id', 'shifts.pos_shift_id', 'shift_reconciliations.difference_cents', 'shift_reconciliations.outcome'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'pos_shift_id' => (int) $r->pos_shift_id, 'amount_cents' => (int) $r->difference_cents, 'outcome' => (string) $r->outcome])->all();
    }

    /** Write-offs that were undone after the till had applied them: the shortage goes back on the cashier's staff account, once each by id. @return list<array{id: int, pos_shift_id: int, amount_cents: int}> */
    private function tillReinstates($site): array
    {
        return \Illuminate\Support\Facades\DB::table('till_reinstatements')->where('site_id', $site->id)->where('created_at', '>=', now()->subDays(60))->orderBy('id')->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'pos_shift_id' => (int) $r->pos_shift_id, 'amount_cents' => (int) $r->amount_cents, 'writeoff_id' => (int) $r->reconciliation_id])->all();
    }
}
