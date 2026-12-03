<?php

namespace Tests\Feature;

use App\Services\LoyaltyCampaigns;
use Tests\TestCase;

/** The conditions and actions the loyalty guide lists that the engine gained later: schedule, outlet, campaign-activated, prompt. Written but not run where this was built. */
class LoyaltyGuideConditionsTest extends TestCase
{
    private function run1(array $defs, string $at = '2026-11-26 12:00'): array
    {
        [$site] = $this->site();
        foreach (\App\Models\Site::where('code', 'CBD')->where('id', '!=', $site->id)->get() as $old) {   // run1() may be called twice in a test
            $old->update(['code' => 'OLD'.$old->id]);
        }
        $site->update(['timezone' => 'Africa/Nairobi', 'code' => 'CBD']);
        $svc = app(LoyaltyCampaigns::class);
        $list = [];
        foreach ($defs as $i => $d) {
            $list[] = ['id' => $i + 1, 'code' => $d['code'], 'name' => $d['code'], 'version' => 1, 'stack_group' => null, 'exclusive' => false, 'definition' => $svc->cleanDefinition($d['def'])];
        }

        return $svc->evaluate($site->refresh(), null, ['order_type' => 'dine_in', 'total_cents' => 10000, 'lines' => [], 'at' => \Illuminate\Support\Carbon::parse($at, 'Africa/Nairobi')], $list);
    }

    public function test_schedule_by_weekday_day_of_month_and_year_date(): void
    {
        $act = [['type' => 'discount_amount', 'value' => 500]];
        $thu = $this->run1([['code' => 'THU', 'def' => ['conditions' => [['type' => 'schedule', 'days' => [4]]], 'actions' => $act]]]);   // 2026-11-26 is a Thursday
        $this->assertSame(500, $thu['discount_cents']);
        $fri = $this->run1([['code' => 'FRI', 'def' => ['conditions' => [['type' => 'schedule', 'days' => [5]]], 'actions' => $act]]]);
        $this->assertSame(0, $fri['discount_cents']);
        $d26 = $this->run1([['code' => 'D26', 'def' => ['conditions' => [['type' => 'schedule', 'month_day' => 26]], 'actions' => $act]]]);
        $this->assertSame(500, $d26['discount_cents']);
        $xmas = $this->run1([['code' => 'XM', 'def' => ['conditions' => [['type' => 'schedule', 'yearly' => '12-25']], 'actions' => $act]]]);
        $this->assertSame(0, $xmas['discount_cents']);
        $xmasDay = $this->run1([['code' => 'XM', 'def' => ['conditions' => [['type' => 'schedule', 'yearly' => '12-25']], 'actions' => $act]]], '2026-12-25 10:00');
        $this->assertSame(500, $xmasDay['discount_cents']);
    }

    public function test_outlet_condition_and_campaign_activated_and_prompt(): void
    {
        $r = $this->run1([
            ['code' => 'CBDONLY', 'def' => ['conditions' => [['type' => 'place_of_sale', 'codes' => ['CBD']]], 'actions' => [['type' => 'discount_amount', 'value' => 100]]]],
            ['code' => 'ELSEWHERE', 'def' => ['conditions' => [['type' => 'place_of_sale', 'codes' => ['AIRPORT']]], 'actions' => [['type' => 'discount_amount', 'value' => 900]]]],
            ['code' => 'FOLLOW', 'def' => ['conditions' => [['type' => 'campaign_activated', 'codes' => ['CBDONLY']]], 'actions' => [['type' => 'prompt', 'text' => 'Offer a coffee']]]],
            ['code' => 'ORPHAN', 'def' => ['conditions' => [['type' => 'campaign_activated', 'codes' => ['NEVER']]], 'actions' => [['type' => 'discount_amount', 'value' => 700]]]],
        ]);
        $this->assertSame(100, $r['discount_cents'], 'only the campaign for this outlet applied; the one that needs another campaign applied only when that one did');
        $this->assertContains('Suggest: Offer a coffee', $r['messages']);
    }

    public function test_conditions_that_need_a_guest_never_apply_to_an_anonymous_order(): void
    {
        $r = $this->run1([['code' => 'LAPSED', 'def' => ['conditions' => [['type' => 'last_visit', 'op' => '>=', 'value' => 30]], 'actions' => [['type' => 'discount_amount', 'value' => 900]]]]]);
        $this->assertSame(0, $r['discount_cents']);
    }
}
