<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Models\StockGroup;
use App\Models\StockItem;
use App\Support\TreeRows;
use Tests\TestCase;

/** Groups and categories nest; the item, product and stock lists show them as trees. */
class TreeViewsTest extends TestCase
{
    private function seedTree(): void
    {
        $food = StockGroup::create(['code' => 'FOOD', 'name' => 'Food', 'position' => 0]);
        $meat = StockGroup::create(['code' => 'MEAT', 'name' => 'Meat', 'parent_id' => $food->id, 'position' => 0]);
        StockGroup::create(['code' => 'BEEF', 'name' => 'Beef', 'parent_id' => $meat->id, 'position' => 0]);
        StockItem::create(['code' => 'STK', 'name' => 'Sirloin', 'unit' => 'kg', 'item_type' => 'product', 'stock_group_id' => StockGroup::where('code', 'BEEF')->value('id')]);
        StockItem::create(['code' => 'LOOSE', 'name' => 'Loose thing', 'unit' => 'each', 'item_type' => 'product']);
    }

    public function test_branch_counts_roll_up_and_unknown_groups_fall_to_no_group(): void
    {
        $g = fn ($id, $p) => (object) ['id' => $id, 'parent_id' => $p, 'name' => "G$id", 'code' => "G$id"];
        $rows = TreeRows::build([$g(1, null), $g(2, 1)], [2 => [['v' => 4], ['v' => 6]], 9 => [['v' => 1]]], ['v']);
        $top = collect($rows)->firstWhere('key', 'g1');
        $this->assertSame(2, $top['count']);
        $this->assertSame(10.0, $top['sum']['v']);
        $this->assertSame(1, collect($rows)->firstWhere('key', 'g0')['count']);
    }

    public function test_stock_items_page_shows_the_tree_and_a_flat_switch(): void
    {
        $this->seedTree();
        $this->actingAs($this->user());
        $this->get(route('inventory.items'))->assertOk()->assertSee('tr-group', false)->assertSee('Sirloin')->assertSee('Loose thing')->assertSee('No group')->assertSee('Flat list');
        $this->get(route('inventory.items', ['view' => 'flat']))->assertOk()->assertDontSee('tr-group', false)->assertSee('Tree view');
        $this->get(route('inventory.items', ['group' => StockGroup::where('code', 'MEAT')->value('id')]))->assertOk()->assertSee('Sirloin')->assertDontSee('Loose thing');
    }

    public function test_groups_page_is_a_tree_with_subgroup_links(): void
    {
        $this->seedTree();
        $this->actingAs($this->user());
        $meat = StockGroup::where('code', 'MEAT')->value('id');
        $this->get(route('inventory.groups'))->assertOk()->assertSee('data-n="g'.$meat.'"', false)->assertSee('+ Subgroup');
        $this->get(route('inventory.groups', ['parent' => $meat]))->assertOk()->assertSee('New subgroup');
    }

    public function test_stock_on_hand_groups_items_under_their_group(): void
    {
        $this->seedTree();
        [$site] = $this->site();
        $this->actingAs($this->user())->get(route('purchasing.stock', ['site' => $site->id]))->assertOk()->assertSee('tr-group', false)->assertSee('Sirloin')->assertSee('Beef');
    }

    public function test_menu_categories_and_items_page_nest(): void
    {
        $u = $this->user();
        $this->entry($u, 'category', ['code' => 'DRINKS', 'name' => 'Drinks']);
        $this->entry($u, 'category', ['code' => 'HOT', 'name' => 'Hot drinks', 'parent' => 'DRINKS']);
        $this->entry($u, 'item', ['code' => 'LATTE', 'name' => 'Latte', 'categories' => ['HOT']]);
        $this->actingAs($u)->get(route('config.index', 'item'))->assertOk()->assertSee('data-p="g', false)->assertSee('Latte')->assertSee('Hot drinks');
        $this->actingAs($u)->get(route('config.index', 'category'))->assertOk()->assertSee('+ Subcategory');
        $this->actingAs($u)->get(route('config.create', 'category').'?parent=DRINKS')->assertOk();
    }

    public function test_blank_code_and_quick_code_are_generated_and_a_duplicate_name_warns(): void
    {
        $u = $this->user();
        $svc = app(\App\Services\PurchasingService::class);
        $a = $svc->saveStockItem($u, null, ['name' => 'Flour', 'unit' => 'kg', 'generate_quick_code' => '1']);
        $b = $svc->saveStockItem($u, null, ['name' => 'flour', 'unit' => 'kg', 'generate_quick_code' => '1']);
        $this->assertMatchesRegularExpression('/^ITM-\d{5}$/', $a->code);
        $this->assertNotSame($a->code, $b->code);
        $this->assertSame('1', $a->quick_code);
        $this->assertSame('2', $b->quick_code);
        $this->assertStringContainsString('also called', (string) session('warn'));
    }
}
