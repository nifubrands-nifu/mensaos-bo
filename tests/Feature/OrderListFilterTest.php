<?php

namespace Tests\Feature;

use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\OrderListFilter;
use Tests\TestCase;

/** Phase 17b: filters on the purchase List of Orders. */
class OrderListFilterTest extends TestCase
{
    private function po($site, $sup, string $status, ?string $expected): PurchaseOrder
    {
        return PurchaseOrder::create(['site_id' => $site->id, 'supplier_id' => $sup->id, 'status' => $status, 'expected_date' => $expected]);
    }

    public function test_parse_drops_unknown_values_and_fixes_reversed_dates(): void
    {
        $f = OrderListFilter::parse(['statuses' => ['draft', 'x; drop'], 'sites' => ['3', 'abc', '-1'], 'from' => '2026-05-02', 'to' => '2026-05-01', 'problems' => ['late', 'nope'], 'cols' => ['bogus']]);
        $this->assertSame(['draft'], $f['statuses']);
        $this->assertSame([3], $f['sites']);
        $this->assertSame('2026-05-01', $f['from']);
        $this->assertSame('2026-05-02', $f['to']);
        $this->assertSame(['late'], $f['problems']);
        $this->assertSame(array_keys(OrderListFilter::COLUMNS), $f['cols']);
        $this->assertNull(OrderListFilter::parse(['from' => '2026-13-45x'])['from']);
    }

    public function test_filters_by_state_supplier_problem_and_site_scope(): void
    {
        [$a] = $this->site('AAA');
        [$b] = $this->site('BBB');
        $s1 = Supplier::create(['name' => 'One']);
        $s2 = Supplier::create(['name' => 'Two']);
        $late = $this->po($a, $s1, 'approved', now()->subDays(3)->toDateString());
        $ontime = $this->po($a, $s1, 'approved', now()->addDays(3)->toDateString());
        $unsent = $this->po($a, $s2, 'draft', now()->toDateString());
        $done = $this->po($b, $s2, 'received', now()->subDays(9)->toDateString());

        $ids = fn (array $in, ?array $scope = null) => OrderListFilter::query(OrderListFilter::parse($in), $scope)->pluck('id')->sort()->values()->all();

        $this->assertSame([$late->id], $ids(['problems' => ['late']]));
        $this->assertSame([$unsent->id], $ids(['problems' => ['send_late']]));
        $this->assertSame([$late->id, $unsent->id], $ids(['problems' => ['late', 'send_late']]));
        $this->assertSame([$late->id, $ontime->id], $ids(['groups' => ['expected']]));
        $this->assertSame([$done->id], $ids(['groups' => ['delivered']]));
        $this->assertSame([$unsent->id, $done->id], $ids(['suppliers' => [$s2->id]]));
        // a user who only sees site A cannot widen the list to site B with a filter
        $this->assertSame([$late->id, $ontime->id, $unsent->id], $ids(['sites' => [$a->id, $b->id]], [$a->id]));
    }

    public function test_list_page_renders_chips_and_empty_state(): void
    {
        $u = $this->user('manager');
        $this->actingAs($u)->get(route('purchasing.orders', ['statuses' => ['draft'], 'q' => '%']))
            ->assertOk()->assertSee('Active filters')->assertSee('No orders match these filters');
    }
}
