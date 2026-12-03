<?php

namespace Tests\Feature;

use App\Models\ControlAlert;
use App\Models\Setting;
use App\Services\AccountingService;
use App\Services\Audit;
use App\Services\AuthorityService;
use App\Services\ControlReportService;
use App\Services\ControlService;
use App\Services\EvidenceService;
use App\Services\FinanceReportService;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Authorisation limits, segregation of duties, suspicious-activity alerts and audit evidence. */
class AuditControlsTest extends TestCase
{
    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        } catch (ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }

    private function lines(string $amt): array
    {
        return [['account' => '6100', 'debit' => $amt, 'credit' => ''], ['account' => '1900', 'debit' => '', 'credit' => $amt]];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_role_limit_stops_approval_and_a_personal_limit_overrides_it(): void
    {
        Setting::put('require_second_approver', 1);
        $gl = app(AccountingService::class);
        $auth = app(AuthorityService::class);
        $a = $this->user('accountant');
        $b = $this->user('accountant');
        $mgr = $this->user('accountant');
        $auth->save($mgr, 'journal.approve', 'role', 'accountant', '1000');
        $big = $gl->manual($a, now()->toDateString(), 'Big', 'r', $this->lines('2000.00'));
        $this->assertSame('pending', $big->status);
        $this->assertSame('OVER_LIMIT', $this->code(fn () => $gl->decide($b, $big, 'approve')));
        $this->assertSame('pending', $big->fresh()->status);
        $auth->save($mgr, 'journal.approve', 'user', (string) $b->id, '5000');
        $this->assertSame('posted', $gl->decide($b, $big->fresh(), 'approve')->status);
        $this->assertSame(1, \DB::table('audit_log')->where('action', 'authority.refused')->count());
    }

    public function test_a_posting_limit_applies_to_manual_journals(): void
    {
        $gl = app(AccountingService::class);
        $a = $this->user('accountant');
        app(AuthorityService::class)->save($this->user('accountant'), 'journal.post', 'user', (string) $a->id, '1000');
        $this->assertSame('OVER_LIMIT', $this->code(fn () => $gl->manual($a, now()->toDateString(), 'Big', 'r', $this->lines('1500.00'))));
        $this->assertSame('OK', $this->code(fn () => $gl->manual($a, now()->toDateString(), 'Small', 'r', $this->lines('500.00'))));
        $this->assertSame('FORBIDDEN', $this->code(fn () => app(AuthorityService::class)->save($this->user('manager'), 'journal.post', 'role', 'manager', '1')));
        $this->assertSame('INVALID', $this->code(fn () => app(AuthorityService::class)->save($this->user('accountant'), 'journal.post', 'role', 'nobody', '1')));
    }

    public function test_segregation_conflicts_are_found_and_accepted_by_someone_else(): void
    {
        $svc = app(ControlService::class);
        $acc = $this->user('accountant');
        $other = $this->user('accountant');
        $mine = collect($svc->conflicts())->filter(fn ($c) => $c['user']->id === $acc->id);
        $this->assertGreaterThan(0, $mine->count());                                         // an accountant posts and closes, prepares and approves payments
        $this->assertTrue($mine->every(fn ($c) => $c['waiver'] === null));
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $svc->waive($acc, $acc, 'journal_post_close', 'ok', null)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->waive($other, $acc, 'journal_post_close', ' ', null)));
        $svc->waive($other, $acc, 'journal_post_close', 'Monthly review by the owner', now()->addMonth()->toDateString());
        $c = collect($svc->conflicts())->first(fn ($c) => $c['user']->id === $acc->id && $c['pair'] === 'journal_post_close');
        $this->assertNotNull($c['waiver']);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->waive($this->user('manager'), $acc, 'journal_post_close', 'x', null)));
    }

    public function test_scan_raises_each_finding_once_and_reviewing_needs_someone_else(): void
    {
        $gl = app(AccountingService::class);
        $a = $this->user('accountant');
        Carbon::setTestNow(now()->setTime(23, 30));
        $gl->manual($a, now()->toDateString(), 'Late round', 'r', $this->lines('100000.00'));
        $svc = app(ControlService::class);
        $new = $svc->scan(now()->toDateString(), now()->toDateString());
        $this->assertSame(1, $new['after_hours'] ?? 0);
        $this->assertSame(1, $new['round_large'] ?? 0);
        $this->assertSame([], array_filter($svc->scan(now()->toDateString(), now()->toDateString())));      // nothing new the second time
        $alert = ControlAlert::where('rule', 'round_large')->first();
        $this->assertSame($a->id, (int) $alert->user_id);
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $svc->review($a, $alert, 'reviewed', 'fine')));
        $other = $this->user('accountant');
        $this->assertSame('INVALID', $this->code(fn () => $svc->review($other, $alert, 'reviewed', '')));
        $this->assertSame('reviewed', $svc->review($other, $alert, 'reviewed', 'Year-end accrual, agreed with the owner')->status);
    }

    public function test_repeated_failed_sign_ins_are_flagged(): void
    {
        for ($i = 0; $i < 5; $i++) {
            Audit::record('auth.failed', 'login');
        }
        $new = app(ControlService::class)->scan(now()->toDateString(), now()->toDateString());
        $this->assertSame(1, $new['failed_logins'] ?? 0);
    }

    public function test_evidence_is_stored_checked_and_cannot_be_swapped(): void
    {
        Storage::fake('local');
        $svc = app(EvidenceService::class);
        $acc = $this->user('accountant');
        $e = $svc->attach($acc, 'close_period', '2026-10', 'Bank reconciliation', UploadedFile::fake()->createWithContent('recon.pdf', '%PDF-1.4 reconciliation'));
        $this->assertSame(hash('sha256', '%PDF-1.4 reconciliation'), $e->sha256);
        $this->assertSame('%PDF-1.4 reconciliation', $svc->open($acc, $e));
        $this->assertSame('INVALID', $this->code(fn () => $svc->attach($acc, 'close_period', 'October', 't', UploadedFile::fake()->create('a.pdf', 1))));
        $this->assertSame('INVALID', $this->code(fn () => $svc->attach($acc, 'other', null, 't', UploadedFile::fake()->create('virus.exe', 1))));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->attach($this->user('manager'), 'other', null, 't', UploadedFile::fake()->create('a.pdf', 1))));
        Storage::disk('local')->put($e->path, 'swapped');
        $this->assertSame('INTEGRITY', $this->code(fn () => $svc->open($acc, $e->fresh())));
    }

    public function test_every_control_report_runs(): void
    {
        $acc = $this->user('accountant');
        Audit::record('auth.login');
        foreach (array_keys(ControlReportService::TYPES) as $type) {
            $res = app(FinanceReportService::class)->run($acc, $type, []);
            foreach ($res['rows'] as $row) {
                $this->assertEqualsCanonicalizing(array_keys($res['columns']), array_keys($row), $type);
            }
        }
    }
}
