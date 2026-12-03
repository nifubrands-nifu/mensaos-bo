<?php

namespace Tests\Feature;

use App\Models\GoliveDefect;
use App\Models\Setting;
use App\Services\Ops\GoLiveService;
use App\Support\ApiError;
use Tests\TestCase;

/** Phase 8: the go-live gate. */
class GoLiveTest extends TestCase
{
    private function svc(): GoLiveService
    {
        return app(GoLiveService::class);
    }

    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        }

        return 'NONE';
    }

    /** The automated checks depend on the environment; for the sign-off rules we hold them green. */
    private function greenAutomation(): void
    {
        $this->partialMock(GoLiveService::class, fn ($m) => $m->shouldReceive('automated')->andReturn([['key' => 'x', 'title' => 'x', 'status' => 'pass', 'detail' => '']]));
    }

    private function signAll(array $by): void
    {
        $i = 0;
        foreach (array_keys(GoLiveService::items()) as $k) {
            $this->svc()->sign($by[$i++ % count($by)], $k, 'Checked and recorded in the release notes.');
        }
    }

    public function test_the_automated_checks_flag_an_unfinished_setup(): void
    {
        $r = collect($this->svc()->automated())->keyBy('key');
        $this->assertSame('fail', $r['env']['status']);                       // tests do not run as production
        $this->assertSame('fail', $r['https']['status']);
        $this->assertSame('fail', $r['backup_fresh']['status']);
        $this->assertSame('fail', $r['restore_tested']['status']);
        $this->assertSame('fail', $r['reconcile']['status']);
        $this->assertSame('fail', $r['owners']['status']);                    // fewer than two owners
        $this->user('owner');
        $this->user('owner');
        $this->assertSame('pass', collect($this->svc()->automated())->keyBy('key')['owners']['status']);
        $this->user('viewer', ['email' => 'demo@example.com']);
        $this->assertSame('fail', collect($this->svc()->automated())->keyBy('key')['demo_users']['status']);
    }

    public function test_signing_needs_a_real_note_a_real_item_and_the_right_permission(): void
    {
        $o = $this->user('owner');
        $this->assertSame('NOTE_REQUIRED', $this->code(fn () => $this->svc()->sign($o, 'pen_test', 'ok')));
        $this->assertSame('BAD_ITEM', $this->code(fn () => $this->svc()->sign($o, 'nonsense', 'Checked everything carefully')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->sign($this->user('manager'), 'pen_test', 'Checked everything carefully')));
        $this->svc()->sign($o, 'pen_test', 'Checked everything carefully');
        $this->assertSame('Checked everything carefully', $this->svc()->status()['signoffs']['pen_test']->note);
    }

    public function test_p0_defects_block_and_cannot_be_accepted_and_p1_needs_someone_else_to_accept(): void
    {
        $a = $this->user('owner');
        $b = $this->user('owner');
        $p0 = $this->svc()->reportDefect($a, 'Tills lose a sale on reconnect', 'P0', null);
        $this->assertContains('Open P0 defect: Tills lose a sale on reconnect', $this->svc()->status()['blockers']);
        $this->assertSame('P0_CANNOT_BE_ACCEPTED', $this->code(fn () => $this->svc()->closeDefect($b, $p0, 'accepted', 'We can live with it for now')));
        $this->svc()->closeDefect($b, $p0, 'resolved', 'Fixed in release 1.0.1 and retested');
        $this->assertNotContains('Open P0 defect: Tills lose a sale on reconnect', $this->svc()->status()['blockers']);
        $p1 = $this->svc()->reportDefect($a, 'Slow report on 90 days', 'P1', null);
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $this->svc()->closeDefect($a, $p1, 'accepted', 'Known and acceptable for now')));
        $this->svc()->closeDefect($b, $p1, 'accepted', 'Known and acceptable for now');
        $this->assertSame('accepted', $p1->refresh()->status);
        $this->assertSame('BAD_VALUE', $this->code(fn () => $this->svc()->reportDefect($a, 'x', 'P9', null)));
    }

    public function test_approval_needs_everything_and_two_signers_then_is_withdrawn_by_a_new_blocker(): void
    {
        $this->greenAutomation();
        $a = $this->user('owner');
        $b = $this->user('owner');
        $this->assertSame('NOT_READY', $this->code(fn () => $this->svc()->approve($a)));
        $this->signAll([$a]);                                                                    // everything signed, but by one person
        $this->assertContains('Sign-offs must come from at least two different people', $this->svc()->status()['blockers']);
        $this->assertSame('NOT_READY', $this->code(fn () => $this->svc()->approve($b)));
        $this->svc()->sign($b, 'privacy', 'Checked against the retention policy and consent forms.');
        $this->assertTrue($this->svc()->status()['ready']);
        $approval = $this->svc()->approve($b);
        $this->assertSame($b->id, $approval['by']);
        $this->assertSame('ALREADY_APPROVED', $this->code(fn () => $this->svc()->sign($a, 'pen_test', 'Checked again, still fine.')));
        $this->svc()->reportDefect($a, 'Wrong tax on one till', 'P0', null);
        $this->assertNull(Setting::get('golive_approval'));                                        // a new P0 withdraws the approval
        $this->assertFalse($this->svc()->status()['ready']);
    }

    public function test_the_approval_can_be_withdrawn_with_a_reason_and_is_audited(): void
    {
        $this->greenAutomation();
        $a = $this->user('owner');
        $b = $this->user('owner');
        $this->signAll([$a, $b]);
        $this->svc()->approve($a);
        $this->assertSame('REASON_REQUIRED', $this->code(fn () => $this->svc()->withdraw($a, ' ')));
        $this->svc()->withdraw($a, 'Found a till on the old version');
        $this->assertNull(Setting::get('golive_approval'));
        $this->assertDatabaseHas('audit_log', ['action' => 'golive.approved']);
        $this->assertDatabaseHas('audit_log', ['action' => 'golive.withdrawn']);
    }

    public function test_the_page_renders_for_those_who_may_and_is_closed_to_others(): void
    {
        $this->actingAs($this->user('owner'))->get(route('ops.golive'))->assertOk()->assertSee('Go-live readiness')->assertSee('Not ready');
        $this->actingAs($this->user('manager'))->post(route('ops.golive.sign'), ['item' => 'pen_test', 'note' => 'Checked everything carefully'])->assertForbidden();
        $this->assertSame(0, GoliveDefect::count());
    }
}
