<?php

namespace Tests\Feature;

use App\Models\BackupRecord;
use App\Models\Setting;
use App\Models\Terminal;
use App\Services\Ops\BackupService;
use App\Services\Ops\DiagnosticsService;
use App\Services\Ops\HealthService;
use App\Support\ApiError;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Phase 7: service health, backups and recovery, diagnostics. */
class OperationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['backoffice.ops.backup_dir' => 'backups-test', 'backoffice.ops.backup_offsite_disk' => null]);
    }

    protected function tearDown(): void
    {
        Storage::disk('local')->deleteDirectory('backups-test');
        parent::tearDown();
    }

    private function h_status(array $r, string $key): string
    {
        return collect($r['checks'])->firstWhere('key', $key)['status'];
    }

    public function test_health_flags_missing_backup_stale_terminals_and_backlog(): void
    {
        [$site] = $this->site('AAA');
        Terminal::create(['site_id' => $site->id, 'code' => 'T1', 'last_seen_at' => now()->subHours(3), 'pending_events' => 500]);
        $r = app(HealthService::class)->report();
        $this->assertSame('fail', $this->h_status($r, 'backups'));
        $this->assertSame('warn', $this->h_status($r, 'terminals'));
        $this->assertSame('fail', $r['status']);
        $this->assertTrue($r['sites'][0]['stale']);
        $this->assertSame(500, $r['sites'][0]['backlog']);
        Terminal::query()->update(['last_seen_at' => now(), 'pending_events' => 3]);
        $this->assertSame('ok', $this->h_status(app(HealthService::class)->report(), 'terminals'));
    }

    public function test_health_page_and_permissions(): void
    {
        $this->actingAs($this->user('owner'))->get(route('ops.health'))->assertOk()->assertSee('Service health');
        $this->actingAs($this->user('owner'))->getJson(route('ops.health'))->assertOk()->assertJsonStructure(['status', 'checks', 'alerts', 'sites']);
        $this->actingAs($this->user('viewer'))->get(route('ops.health'))->assertForbidden();
        $this->actingAs($this->user('manager'))->get(route('ops.health'))->assertOk();                         // may look
        $this->actingAs($this->user('manager'))->post(route('ops.backups.create'))->assertForbidden();        // may not change
        $this->actingAs($this->user('manager'))->get(route('ops.bundle'))->assertForbidden();
    }

    public function test_backup_is_encrypted_checksummed_verified_and_tampering_is_caught(): void
    {
        $this->user('owner', ['name' => 'Findable Person']);
        $svc = app(BackupService::class);
        $rec = $svc->create($this->user('owner'));
        $this->assertSame('ok', $rec->status);
        $this->assertGreaterThan(0, $rec->manifest['users']);
        $full = Storage::disk('local')->path($rec->path);
        $this->assertStringNotContainsString('Findable Person', (string) file_get_contents($full));          // encrypted at rest
        $ok = $svc->verify($this->user('owner'), $rec);
        $this->assertTrue($ok->verified_ok);
        $this->assertSame('integrity', $ok->verified_how);
        file_put_contents($full, 'x', FILE_APPEND);
        $bad = $svc->verify($this->user('owner'), $rec->refresh());
        $this->assertFalse($bad->verified_ok);
        $this->assertStringContainsString('checksum', $bad->verified_message);
    }

    public function test_a_backup_made_with_another_key_cannot_be_read(): void
    {
        $svc = app(BackupService::class);
        $rec = $svc->create($this->user('owner'));
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        app()->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Crypt::clearResolvedInstance('encrypter');
        $r = $svc->readCounts($rec->refresh());
        $this->assertFalse($r['ok']);
    }

    public function test_prune_keeps_the_minimum_the_newest_good_and_the_newest_tested(): void
    {
        config(['backoffice.ops.backup_keep_min' => 2, 'backoffice.ops.backup_retention_days' => 30]);
        $svc = app(BackupService::class);
        $ids = [];
        for ($n = 0; $n < 5; $n++) {
            $ids[] = $svc->create($this->user('owner'))->id;
        }
        BackupRecord::query()->update(['created_at' => now()->subDays(60)]);
        BackupRecord::find($ids[0])->update(['verified_ok' => true, 'verified_at' => now(), 'verified_how' => 'restore']);     // the oldest is the only tested one
        $n = $svc->prune($this->user('owner'));
        $left = BackupRecord::whereNull('pruned_at')->pluck('id')->sort()->values()->all();
        $this->assertSame(2, $n);
        $this->assertContains($ids[0], $left);          // newest tested
        $this->assertContains($ids[4], $left);          // newest good
        $this->assertFalse(Storage::disk('local')->exists(BackupRecord::find($ids[1])->path));
    }

    public function test_restore_drill_loads_a_backup_into_an_empty_database(): void
    {
        $svc = app(BackupService::class);
        $this->user('owner');
        $this->site('DRL');
        $rec = $svc->create($this->user('owner'));
        $d = $svc->restoreDrill($this->user('owner'), $rec);
        $this->assertTrue((bool) $d->verified_ok, (string) $d->verified_message);
        $this->assertSame('restore', $d->verified_how);
    }

    public function test_health_backup_check_turns_ok_only_with_a_fresh_good_backup(): void
    {
        $svc = app(BackupService::class);
        $rec = $svc->create($this->user('owner'));
        $this->assertSame('warn', $this->h_status(app(HealthService::class)->report(), 'backups'));       // fresh, but no off-site copy and never restore-tested
        $rec->update(['created_at' => now()->subHours(40)]);
        $this->assertSame('fail', $this->h_status(app(HealthService::class)->report(), 'backups'));       // older than the recovery point target
    }

    public function test_diagnostics_search_by_correlation_and_the_bundle_is_clean(): void
    {
        $u = $this->user('owner');
        $this->actingAs($u)->withHeaders(['X-Correlation-Id' => 'corr-test-12345'])->post(route('ops.notice'), ['notice' => 'Update at 23:00'])->assertRedirect()->assertHeader('X-Correlation-Id', 'corr-test-12345');
        $this->assertSame('Update at 23:00', Setting::get('maintenance_notice'));
        $rows = app(DiagnosticsService::class)->search($u, 'corr-test-12345', null);
        $this->assertSame('maintenance.notice', $rows[0]['what']);
        $this->assertSame('audit', $rows[0]['source']);
        $b = app(DiagnosticsService::class)->bundle($u);
        $json = json_encode($b);
        $this->assertStringNotContainsString(config('app.key'), $json);
        $this->assertArrayHasKey('versions', $b);
        $this->assertArrayHasKey('integrations', $b);
        $this->expectException(ApiError::class);
        app(DiagnosticsService::class)->bundle($this->user('manager'));
    }

    public function test_bad_correlation_ids_are_replaced_not_trusted(): void
    {
        $u = $this->user('owner');
        $res = $this->actingAs($u)->withHeaders(['X-Correlation-Id' => "bad id\r\n<script>"])->get(route('ops.health'));
        $this->assertMatchesRegularExpression('/^[a-z0-9]{16}$/', $res->headers->get('X-Correlation-Id'));
    }

    public function test_maintenance_notice_shows_on_pages(): void
    {
        Setting::put('maintenance_notice', 'Restart tonight');
        $this->actingAs($this->user('owner'))->get(route('ops.health'))->assertSee('Restart tonight');
    }

    public function test_restore_brings_back_deleted_rows_and_works_from_a_file_alone(): void
    {
        $svc = app(BackupService::class);
        $keep = $this->user('owner', ['name' => 'Restorable Person']);
        $rec = $svc->create($this->user('owner'));
        \App\Models\User::where('id', $keep->id)->delete();
        $this->assertNull(\App\Models\User::find($keep->id));
        $fromFile = $svc->recordFromFile($rec->path);              // what a fresh database has: only the file and its sidecar
        $this->assertNotNull($fromFile);
        $r = $svc->restoreInto($fromFile);
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame('Restorable Person', \Illuminate\Support\Facades\DB::table('users')->where('id', $keep->id)->value('name'));
        $this->assertNull($svc->recordFromFile('../.env'));
        $this->assertNull($svc->recordFromFile('backups-test/missing.mentorbak'));
    }

    public function test_a_damaged_backup_is_refused_before_anything_is_wiped(): void
    {
        $svc = app(BackupService::class);
        $keep = $this->user('owner');
        $rec = $svc->create($this->user('owner'));
        file_put_contents(Storage::disk('local')->path($rec->path), 'x', FILE_APPEND);
        $r = $svc->restoreInto($rec->refresh());
        $this->assertFalse($r['ok']);
        $this->assertNotNull(\App\Models\User::find($keep->id));
    }
}
