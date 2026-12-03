<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\GlAccount;
use App\Models\HouseEntry;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SalePayment;
use App\Models\Shift;
use App\Models\ShiftReconciliation;
use App\Models\Site;
use App\Models\StaffCharge;
use App\Services\ShiftDeskService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** The Till Shift Manager: colours, the X/Z report with receipts, and verifying every payment mode and the cash before a shift is accepted. */
class TillShiftManagerTest extends TestCase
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

    private int $pay = 0;

    private function shift(Site $site, int $id, array $over = []): Shift
    {
        return Shift::create($over + ['site_id' => $site->id, 'pos_shift_id' => $id, 'cashier' => 'Kerry', 'status' => 'closed', 'opened_at' => now()->subHours(8), 'closed_at' => now()->subHour(), 'opening_cents' => 0,
            'expected_cents' => 100000, 'counted_cents' => 100000, 'variance_cents' => 0, 'count_result' => 'exact', 'count_attempts' => 1, 'counts' => [['attempt' => 1, 'amount_cents' => 100000, 'at' => null]]]);
    }

    private function sale(Site $site, Shift $sh, int $order, int $total, string $tender, array $over = []): Sale
    {
        $s = Sale::create($over + ['site_id' => $site->id, 'pos_order_id' => $order, 'status' => 'closed', 'waiter' => 'Kerry', 'pos_shift_id' => $sh->pos_shift_id, 'closed_at' => now()->subHours(2), 'subtotal_cents' => $total, 'discount_cents' => 0, 'tax_cents' => 0, 'total_cents' => $total, 'paid_cents' => $total]);
        SalePayment::create(['site_id' => $site->id, 'pos_payment_id' => ++$this->pay, 'pos_order_id' => $order, 'method' => str_contains($tender, ':') ? 'house' : strtolower($tender), 'tender_label' => $tender, 'amount_cents' => $total, 'pos_shift_id' => $sh->pos_shift_id, 'paid_at' => now()->subHours(2)]);
        SaleLine::create(['sale_id' => $s->id, 'site_id' => $site->id, 'name' => 'Lemon cake', 'qty' => 1, 'unit_cents' => $total, 'total_cents' => $total]);

        return $s;
    }

    private function emp(string $name): Employee
    {
        [$f, $l] = explode(' ', $name.' X');

        return Employee::create(['first_name' => $f, 'last_name' => $l, 'display_name' => $name, 'status' => 'active']);
    }

    public function test_shifts_are_coloured_by_what_happened_to_them(): void
    {
        [$site] = $this->site('AAA');
        $open = $this->shift($site, 1, ['status' => 'open', 'closed_at' => null, 'variance_cents' => null, 'count_result' => null]);
        $black = $this->shift($site, 2);
        $red = $this->shift($site, 3, ['variance_cents' => -500, 'count_result' => 'short', 'shortage_cents' => 500]);
        $yellow = $this->shift($site, 4, ['variance_cents' => 700, 'count_result' => 'over', 'surplus_cents' => 700]);
        $green = $this->shift($site, 5, ['variance_cents' => -500, 'count_result' => 'short', 'review_status' => 'verified']);
        $old = $this->shift($site, 6, ['variance_cents' => -100, 'count_result' => null]);   // a shift from before the count was reported
        $this->assertSame(['ongoing', 'closed', 'short', 'over', 'verified', 'short'], array_map(fn ($s) => ShiftDeskService::state($s), [$open, $black, $red, $yellow, $green, $old]));
        $this->assertSame('blue', ShiftDeskService::STATES['ongoing']['tone']);
        $this->assertSame('black', ShiftDeskService::STATES['closed']['tone']);
        $this->assertSame('red', ShiftDeskService::STATES['short']['tone']);
        $this->assertSame('yellow', ShiftDeskService::STATES['over']['tone']);
        $this->assertSame('green', ShiftDeskService::STATES['verified']['tone']);

        $m = $this->user('manager');
        $this->actingAs($m)->get(route('till.index'))->assertOk()->assertSee('row-blue', false)->assertSee('row-red', false)->assertSee('row-yellow', false)->assertSee('row-green', false)->assertSee('row-black', false);
        $this->actingAs($m)->get(route('till.index', ['state' => 'short']))->assertOk()->assertSee('>#3<', false)->assertDontSee('>#4<', false);
        $list = app(ShiftDeskService::class)->listing($m, []);
        $this->assertSame(['ongoing' => 1, 'closed' => 1, 'short' => 2, 'over' => 1, 'verified' => 1], $list['counts']);
        $this->assertSame($open->id, $list['rows']->first()->id, 'ongoing shifts come first');
    }

    public function test_the_report_shows_receipts_modes_and_tallies_complimentary_as_zero_and_names_the_staff_member(): void
    {
        [$site] = $this->site('AAA');
        $sh = $this->shift($site, 10, ['expected_cents' => 100000]);
        $a = $this->sale($site, $sh, 501, 116000, 'Cash', ['subtotal_cents' => 100000, 'discount_cents' => 10000, 'tax_cents' => 16000, 'fee_cents' => 10000]);
        $this->sale($site, $sh, 502, 50000, 'Complimentary: Owner');
        $this->sale($site, $sh, 503, 30000, 'Staff to pay: Jane Doe');
        HouseEntry::create(['site_id' => $site->id, 'pos_entry_id' => 1, 'type' => 'charge', 'kind' => 'staff', 'employee' => 'Jane Doe', 'account_name' => 'Jane Doe', 'amount_cents' => 30000, 'pos_order_id' => 503, 'pos_shift_id' => 10]);
        $this->sale($site, $sh, 504, 80000, 'M-Pesa');
        $r = app(ShiftDeskService::class)->report($sh);
        $this->assertSame('Z', $r['kind']);
        $this->assertSame(3, $r['totals']['count'] - $r['totals']['comp_count'], 'cash, staff and M-Pesa receipts pay; the complimentary one does not');
        $this->assertSame(50000, $r['totals']['comp_value']);
        $this->assertSame(116000 + 30000 + 80000, $r['totals']['total'], 'complimentary adds nothing to the total');
        $this->assertSame(116000 + 80000, $r['money_in'], 'staff-to-pay and complimentary are not money received');
        $this->assertSame(30000, $r['totals']['staff_total']);
        $kinds = collect($r['receipts'])->mapWithKeys(fn ($x) => [$x['sale']->pos_order_id => $x['kind']]);
        $this->assertSame(['501' => 'normal', '502' => 'complimentary', '503' => 'staff', '504' => 'normal'], $kinds->mapWithKeys(fn ($v, $k) => [(string) $k => $v])->all());
        $this->assertSame(0, collect($r['receipts'])->firstWhere(fn ($x) => $x['sale']->pos_order_id === 502)['payable']);

        $m = $this->user('manager');
        $this->actingAs($m)->get(route('till.shift', $sh->id))->assertOk()->assertSee('Z REPORT')->assertSee('#501')->assertSee('staff: Jane Doe')->assertSee('complimentary')->assertSee('value 500.00')->assertSee('Payment modes');
        $this->actingAs($m)->get(route('till.receipt', $a->id))->assertOk()->assertSee('Lemon cake')->assertSee('Subtotal')->assertSee('1,000.00')->assertSee('160.00')->assertSee('Total');
        $comp = Sale::where('pos_order_id', 502)->first();
        $this->actingAs($m)->get(route('till.receipt', $comp->id))->assertOk()->assertSee('COMPLIMENTARY')->assertSee('Payable (tallies as)');
        $staff = Sale::where('pos_order_id', 503)->first();
        $this->actingAs($m)->get(route('till.receipt', $staff->id))->assertOk()->assertSee('STAFF TO PAY')->assertSee('Jane Doe');
    }

    public function test_an_ongoing_shift_gives_the_x_report(): void
    {
        [$site] = $this->site('AAA');
        $sh = $this->shift($site, 11, ['status' => 'open', 'closed_at' => null, 'expected_cents' => null, 'counted_cents' => null, 'variance_cents' => null, 'count_result' => null, 'opening_cents' => 5000]);
        $this->sale($site, $sh, 601, 20000, 'Cash');
        $r = app(ShiftDeskService::class)->report($sh);
        $this->assertSame('X', $r['kind']);
        $this->assertSame(25000, $r['drawer']['expected']);
        $this->assertNull($r['checklist']);
        $this->actingAs($this->user('manager'))->get(route('till.shift', $sh->id))->assertOk()->assertSee('X REPORT');
    }

    public function test_a_mode_that_matches_is_verified_and_one_that_is_short_goes_to_staff_or_is_written_off_to_the_expense_account(): void
    {
        [$site] = $this->site('AAA');
        $sh = $this->shift($site, 20);
        $this->sale($site, $sh, 701, 100000, 'M-Pesa');
        $this->sale($site, $sh, 702, 200000, 'Visa card');
        $this->sale($site, $sh, 703, 50000, 'Bank transfer');
        $svc = app(ShiftDeskService::class);
        $m = $this->user('manager');
        $jane = $this->emp('Jane Doe');
        $this->assertEqualsCanonicalizing(['M-Pesa', 'Visa card', 'Bank transfer'], collect($svc->checklist($sh)['modes'])->pluck('label')->all());
        $this->assertNotContains('Cash', collect($svc->checklist($sh)['modes'])->pluck('label')->all());

        $svc->verifyMode($m, $sh, 'M-Pesa', ['action' => 'match']);
        $this->assertSame('verified', ShiftReconciliation::where('mode_label', 'M-Pesa')->value('outcome'));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->verifyMode($m, $sh, 'M-Pesa', ['action' => 'match'])));

        // card: 1 500.00 reached the bank of 2 000.00, the 500.00 is put on Jane
        $this->assertSame('INVALID', $this->code(fn () => $svc->verifyMode($m, $sh, 'Visa card', ['action' => 'staff', 'received' => '1500', 'employee_id' => '', 'reason' => 'short settlement'])), 'a staff member must be chosen');
        $this->assertSame('INVALID', $this->code(fn () => $svc->verifyMode($m, $sh, 'Visa card', ['action' => 'staff', 'received' => '1500', 'employee_id' => $jane->id, 'reason' => ''])), 'a reason is needed');
        $svc->verifyMode($m, $sh, 'Visa card', ['action' => 'staff', 'received' => '1500', 'employee_id' => $jane->id, 'reason' => 'short settlement']);
        $c = StaffCharge::firstOrFail();
        $this->assertSame([$jane->id, 50000, 'open'], [$c->employee_id, $c->amount_cents, $c->status]);
        $je = JournalEntry::findOrFail($c->journal_entry_id);
        $lines = $je->lines->mapWithKeys(fn ($l) => [GlAccount::find($l->gl_account_id)->system_key => [$l->debit_cents, $l->credit_cents]]);
        $this->assertSame([50000, 0], $lines['staff_receivable']);
        $this->assertSame([0, 50000], $lines['card_clearing']);

        // bank transfer: 300.00 of 500.00 arrived, the 200.00 is written off
        $svc->verifyMode($m, $sh, 'Bank transfer', ['action' => 'writeoff', 'received' => '300', 'reason' => 'bank fee']);
        $rec = ShiftReconciliation::where('mode_label', 'Bank transfer')->firstOrFail();
        $this->assertSame(['writeoff', 20000], [$rec->outcome, $rec->difference_cents]);
        $wo = GlAccount::where('system_key', 'till_writeoff')->firstOrFail();
        $this->assertSame('expense', $wo->type, 'the write-off account is an expense account in the chart');
        $this->assertSame(20000, (int) JournalEntry::findOrFail($rec->journal_entry_id)->lines->firstWhere('gl_account_id', $wo->id)->debit_cents);
        $this->assertSame(0, StaffCharge::where('reconciliation_id', $rec->id)->count());
    }

    public function test_more_received_than_the_system_says_is_noted_and_posts_nothing(): void
    {
        [$site] = $this->site('AAA');
        $sh = $this->shift($site, 21);
        $this->sale($site, $sh, 801, 100000, 'M-Pesa');
        $svc = app(ShiftDeskService::class);
        $m = $this->user('manager');
        $this->assertSame('INVALID', $this->code(fn () => $svc->verifyMode($m, $sh, 'M-Pesa', ['action' => 'writeoff', 'received' => '1200', 'reason' => ''])));
        $svc->verifyMode($m, $sh, 'M-Pesa', ['action' => 'writeoff', 'received' => '1200', 'reason' => 'customer paid extra']);
        $this->assertSame('over', ShiftReconciliation::first()->outcome);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_a_cash_shortage_is_charged_to_the_cashier_or_written_off_and_the_till_is_told(): void
    {
        [$site, $token] = $this->site('AAA');
        $svc = app(ShiftDeskService::class);
        $m = $this->user('manager');
        $kerry = $this->emp('Kerry');
        $short = $this->shift($site, 30, ['expected_cents' => 100000, 'counted_cents' => 99500, 'variance_cents' => -500, 'count_result' => 'short', 'shortage_cents' => 500]);
        $this->assertSame('INVALID', $this->code(fn () => $svc->verifyCash($m, $short, ['action' => 'verify'])), 'a shortage cannot just be verified');
        $this->assertSame('INVALID', $this->code(fn () => $svc->verifyCash($m, $short, ['action' => 'writeoff', 'reason' => ''])));
        $svc->verifyCash($m, $short, ['action' => 'staff']);   // confirm the charge: it defaults to the cashier
        $rec = ShiftReconciliation::where('shift_id', $short->id)->firstOrFail();
        $this->assertSame(['staff', $kerry->id, 500, false], [$rec->outcome, $rec->employee_id, (int) StaffCharge::value('amount_cents'), $rec->till_reverse], 'it is already on the cashier on the till: nothing to reverse there');

        $wo = $this->shift($site, 31, ['expected_cents' => 100000, 'counted_cents' => 99000, 'variance_cents' => -1000, 'count_result' => 'short', 'shortage_cents' => 1000]);
        $svc->verifyCash($m, $wo, ['action' => 'writeoff', 'reason' => 'float error agreed with the owner']);
        $r2 = ShiftReconciliation::where('shift_id', $wo->id)->firstOrFail();
        $this->assertSame(['writeoff', true], [$r2->outcome, $r2->till_reverse]);
        $this->assertSame(10, (int) (JournalEntry::findOrFail($r2->journal_entry_id)->lines->sum('debit_cents') / 100));

        $hb = $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/v1/sync/heartbeat', ['terminal' => 'T1'])->assertOk()->json('till_writeoffs');
        $this->assertSame([['id' => $r2->id, 'pos_shift_id' => 31, 'amount_cents' => 1000, 'outcome' => 'writeoff']], $hb);
    }

    public function test_exact_cash_is_verified_and_a_surplus_needs_a_note(): void
    {
        [$site] = $this->site('AAA');
        $svc = app(ShiftDeskService::class);
        $m = $this->user('manager');
        $svc->verifyCash($m, $this->shift($site, 40), ['action' => 'verify']);
        $this->assertSame('verified', ShiftReconciliation::first()->outcome);
        $over = $this->shift($site, 41, ['variance_cents' => 700, 'count_result' => 'over', 'surplus_cents' => 700]);
        $this->assertSame('INVALID', $this->code(fn () => $svc->verifyCash($m, $over, ['action' => 'verify'])));
        $svc->verifyCash($m, $over, ['action' => 'verify', 'reason' => 'guest left a tip in the drawer']);
        $this->assertSame('over', ShiftReconciliation::where('shift_id', $over->id)->value('outcome'));
    }

    public function test_a_shift_is_accepted_only_after_every_mode_and_the_cash_are_verified(): void
    {
        [$site] = $this->site('AAA');
        $sh = $this->shift($site, 50);
        $this->sale($site, $sh, 901, 100000, 'M-Pesa');
        $svc = app(ShiftDeskService::class);
        $m = $this->user('manager');
        $this->assertSame('NOT_VERIFIED', $this->code(fn () => $svc->accept($m, $sh, null)));
        $svc->verifyMode($m, $sh, 'M-Pesa', ['action' => 'match']);
        $this->assertSame('NOT_VERIFIED', $this->code(fn () => $svc->accept($m, $sh, null)), 'the cash is still to verify');
        $this->assertSame(['Cash'], $svc->checklist($sh)['pending']);
        $svc->verifyCash($m, $sh, ['action' => 'verify']);
        $svc->accept($m, $sh, 'all matched');
        $sh->refresh();
        $this->assertSame('verified', ShiftDeskService::state($sh));
        $this->assertSame($m->id, $sh->reviewed_by);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->accept($m, $sh, null)));
        $this->assertDatabaseHas('audit_log', ['action' => 'shift.accepted']);
        $this->actingAs($m)->get(route('till.shift', $sh->id))->assertOk()->assertSee('Accepted');
    }

    public function test_an_ongoing_shift_cannot_be_verified_and_rights_are_enforced(): void
    {
        [$site] = $this->site('AAA');
        $open = $this->shift($site, 60, ['status' => 'open', 'closed_at' => null, 'variance_cents' => null, 'count_result' => null]);
        $closed = $this->shift($site, 61);
        $svc = app(ShiftDeskService::class);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->verifyCash($this->user('manager'), $open, ['action' => 'verify'])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->verifyCash($this->user('viewer'), $closed, ['action' => 'verify'])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->listing($this->user('viewer'), [])));
        $this->actingAs($this->user('viewer'))->get(route('till.index'))->assertForbidden();
        $this->actingAs($this->user('viewer'))->post(route('till.accept', $closed->id))->assertForbidden();
        $this->actingAs($this->user('manager'))->post(route('till.cash', $closed->id), ['action' => 'verify'])->assertRedirect(route('till.shift', $closed->id));
    }

    public function test_a_user_cannot_open_a_shift_of_a_site_they_cannot_see(): void
    {
        [$a] = $this->site('AAA');
        [$b] = $this->site('BBB');
        $sh = $this->shift($b, 70);
        $u = $this->user('manager', ['all_sites' => false]);
        $u->sites()->sync([$a->id]);
        $this->actingAs($u)->get(route('till.shift', $sh->id))->assertNotFound();
    }
}
