<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\Site;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\Storage;
use App\Models\User;
use App\Services\Ingestor;
use App\Services\SaleDepletionService;
use Database\Seeders\StarterInventorySeeder;
use Database\Seeders\StarterSetupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Written but never executed in the build environment. */
class StarterInventoryTest extends TestCase
{
    use RefreshDatabase;

    private function qty(string $site, string $storage, string $code): float
    {
        $sid = Storage::where('site_id', Site::where('code', $site)->value('id'))->where('code', $storage)->value('id');

        return (float) (StockBalance::where('storage_id', $sid)->where('stock_item_id', StockItem::where('code', $code)->value('id'))->value('qty') ?? 0);
    }

    private function world(): array
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'o@x.test', 'password' => 'a-long-password-1', 'role' => 'owner', 'all_sites' => true, 'is_active' => true]);
        $this->seed(StarterSetupSeeder::class);
        $site = Site::create(['code' => 'MAIN', 'name' => 'Main site', 'timezone' => 'Africa/Nairobi', 'currency' => 'KES', 'is_active' => true]);
        $seed = app(StarterInventorySeeder::class);
        $seed->master($owner);
        $seed->stockSite($owner, $site);

        return [$owner, $site, $seed];
    }

    private function sale(Site $site, int $order, array $line): Sale
    {
        $sale = Sale::create(['site_id' => $site->id, 'pos_order_id' => $order, 'status' => 'closed', 'closed_at' => now(), 'business_date' => now()->toDateString(), 'subtotal_cents' => 1000, 'discount_cents' => 0, 'tax_cents' => 0, 'total_cents' => 1000, 'paid_cents' => 1000]);
        SaleLine::create(['sale_id' => $sale->id, 'site_id' => $site->id, 'unit_cents' => 1000, 'total_cents' => 1000] + $line);

        return $sale;
    }

    public function test_a_new_site_gets_a_main_store_a_kitchen_and_a_bar(): void
    {
        $this->seed(StarterSetupSeeder::class);   // the places and their types
        $site = Site::create(['code' => 'X1', 'name' => 'X', 'timezone' => 'Africa/Nairobi', 'currency' => 'KES', 'is_active' => true]);
        $this->assertSame(['BAR', 'KIT', 'MAIN'], Storage::where('site_id', $site->id)->orderBy('code')->pluck('code')->all());
        $this->assertSame(2, Storage::where('site_id', $site->id)->where('purpose', 'revenue')->count());
        $dep = app(SaleDepletionService::class);
        $this->assertSame('KIT', $dep->storageFor($site->id, 'KITCHEN')?->code);
        $this->assertSame('KIT', $dep->storageFor($site->id, 'COUNTER')?->code, 'a place nobody claims goes to the store with no list');
        $this->assertSame('BAR', $dep->storageFor($site->id, 'BAR')?->code, 'a Bar-type place goes to the bar');
        $this->assertNull($dep->storageFor($site->id, null), 'a line with no place takes nothing: categories never decide');
    }

    public function test_the_starter_menu_gets_stock_recipes_and_semi_finished_items(): void
    {
        [, $site, $seed] = $this->world();
        $this->assertSame([], $seed->failures);
        $this->assertSame('semi_finished', StockItem::where('code', 'DOUGH')->value('item_type'));
        $this->assertGreaterThan(20, DB::table('recipe_versions')->where('scope', 'menu')->count());
        $this->assertGreaterThan(0, $this->qty('MAIN', 'KIT', 'DOUGH'), 'dough was made and issued to the kitchen');
        $this->assertSame(100.0, $this->qty('MAIN', 'KIT', 'PATTY'));
        $this->assertSame(120.0, $this->qty('MAIN', 'BAR', 'ALE'));
        $this->assertStringContainsString('CHED', (string) ConfigEntry::where('entity', 'modifier_group')->whereRaw('lower(code) = ?', ['toppings'])->first()->data['stock_use']);
    }

    public function test_a_pizza_sale_takes_its_size_and_its_toppings_out_at_once_and_a_void_puts_them_back(): void
    {
        [, $site] = $this->world();
        $dough = $this->qty('MAIN', 'KIT', 'DOUGH');
        $ched = $this->qty('MAIN', 'KIT', 'CHED');
        $dep = app(SaleDepletionService::class);
        $sale = $this->sale($site, 1, ['sku' => 'margherita-pizza', 'name' => 'Margherita Pizza', 'category' => 'Chef\'s Picks', 'production_place' => 'KITCHEN', 'size' => '45 cm', 'qty' => 2,
            'modifiers' => [['name' => 'Cheddar', 'qty' => 2, 'default_qty' => 0, 'half' => false]]]);
        $dep->sync($sale->fresh());
        $this->assertEqualsWithDelta($dough - 0.5, $this->qty('MAIN', 'KIT', 'DOUGH'), 0.001, '2 pizzas of 45 cm use 0.25 kg of dough each');
        $this->assertEqualsWithDelta($ched - 0.12, $this->qty('MAIN', 'KIT', 'CHED'), 0.001, '2 portions of cheddar on each of 2 pizzas at 0.03 kg');
        $sale->update(['status' => 'voided']);
        $dep->sync($sale->fresh());
        $this->assertEqualsWithDelta($dough, $this->qty('MAIN', 'KIT', 'DOUGH'), 0.001);
        $this->assertEqualsWithDelta($ched, $this->qty('MAIN', 'KIT', 'CHED'), 0.001);
    }

    public function test_a_default_ingredient_taken_off_a_burger_puts_its_stock_back_and_a_drink_comes_out_of_the_bar(): void
    {
        [, $site] = $this->world();
        $dep = app(SaleDepletionService::class);
        $onion = $this->qty('MAIN', 'KIT', 'ONIO');
        $patty = $this->qty('MAIN', 'KIT', 'PATTY');
        $dep->sync($this->sale($site, 2, ['sku' => 'classic-burger', 'name' => 'Classic Burger', 'category' => 'Wood-Fired', 'production_place' => 'KITCHEN', 'qty' => 1,
            'modifiers' => [['name' => 'Onion', 'qty' => 0, 'default_qty' => 1, 'half' => false], ['name' => 'Beef patty', 'qty' => 2, 'default_qty' => 1, 'half' => false]]])->fresh());
        $this->assertEqualsWithDelta($patty - 2, $this->qty('MAIN', 'KIT', 'PATTY'), 0.001, 'one patty in the recipe and one extra');
        $this->assertEqualsWithDelta($onion, $this->qty('MAIN', 'KIT', 'ONIO'), 0.001, 'the recipe takes 0.02 and taking the onion off puts 0.02 back');
        $dep->sync($this->sale($site, 3, ['sku' => 'craft-ale', 'name' => 'Craft Ale', 'category' => 'Alcoholic', 'production_place' => 'BAR', 'qty' => 3])->fresh());
        $this->assertSame(117.0, $this->qty('MAIN', 'BAR', 'ALE'));
    }

    public function test_the_modifiers_a_till_sends_are_kept_and_the_sale_takes_its_stock_when_it_syncs(): void
    {
        [, $site] = $this->world();
        $before = $this->qty('MAIN', 'KIT', 'PATTY');
        $ing = app(Ingestor::class);
        $sale = new \ReflectionMethod($ing, 'lines');
        $sale->setAccessible(true);
        $s = Sale::create(['site_id' => $site->id, 'pos_order_id' => 9, 'status' => 'closed', 'closed_at' => now(), 'business_date' => now()->toDateString(), 'subtotal_cents' => 0, 'discount_cents' => 0, 'tax_cents' => 0, 'total_cents' => 0, 'paid_cents' => 0]);
        $sale->invoke($ing, $s, [['name' => 'Classic Burger', 'sku' => 'classic-burger', 'category' => 'Wood-Fired', 'production_place' => 'KITCHEN', 'qty' => 1, 'unit_price_cents' => 1200, 'total_cents' => 1200,
            'modifiers' => [['name' => 'Beef patty', 'qty' => 2, 'default_qty' => 1, 'half' => false, 'production_place' => 'KITCHEN']]]]);
        $this->assertSame('Beef patty', SaleLine::where('sale_id', $s->id)->first()->modifiers[0]['name']);
        app(SaleDepletionService::class)->sync($s->fresh());
        $this->assertEqualsWithDelta($before - 2, $this->qty('MAIN', 'KIT', 'PATTY'), 0.001);
    }

    public function test_an_option_made_at_its_own_place_takes_stock_from_that_places_store(): void
    {
        [, $site] = $this->world();
        $kit = $this->qty('MAIN', 'KIT', 'CHED');
        app(SaleDepletionService::class)->sync($this->sale($site, 4, ['sku' => 'margherita-pizza', 'name' => 'Margherita Pizza', 'production_place' => 'KITCHEN', 'size' => '30 cm', 'qty' => 1,
            'modifiers' => [['name' => 'Cheddar', 'qty' => 1, 'default_qty' => 0, 'half' => false, 'production_place' => 'BAR']]])->fresh());
        $this->assertSame($kit, $this->qty('MAIN', 'KIT', 'CHED'), 'made at the bar, so not out of the kitchen');
        $this->assertEqualsWithDelta(-0.03, $this->qty('MAIN', 'BAR', 'CHED'), 0.001, 'the bar store went below zero: the till cannot refuse a sale, and the count shows it');
    }
    public function test_an_old_till_line_without_a_place_takes_the_place_its_item_is_configured_with(): void
    {
        [, $site] = $this->world();
        $ale = $this->qty('MAIN', 'BAR', 'ALE');
        $line = ['sku' => 'craft-ale', 'name' => 'Craft Ale', 'category' => 'Alcoholic', 'qty' => 2];   // no production_place, as an old till sends it
        app(SaleDepletionService::class)->sync($this->sale($site, 5, $line)->fresh());
        $this->assertSame($ale - 2, $this->qty('MAIN', 'BAR', 'ALE'));
    }

    public function test_one_option_can_use_several_stock_items_and_a_swap_puts_the_default_back(): void
    {
        [, $site] = $this->world();
        $g = ConfigEntry::where('entity', 'modifier_group')->whereRaw('lower(code) = ?', ['toppings'])->first();
        $g->update(['data' => array_merge($g->data, ['stock_use' => "Cheddar | CHED | 0.03\nCheddar | PATTY | -1"])]);
        $ched = $this->qty('MAIN', 'KIT', 'CHED');
        $patty = $this->qty('MAIN', 'KIT', 'PATTY');
        app(SaleDepletionService::class)->sync($this->sale($site, 6, ['sku' => 'classic-burger', 'name' => 'Classic Burger', 'production_place' => 'KITCHEN', 'qty' => 1,
            'modifiers' => [['name' => 'Cheddar', 'qty' => 1, 'default_qty' => 0, 'half' => false]]])->fresh());
        $this->assertEqualsWithDelta($ched - 0.03, $this->qty('MAIN', 'KIT', 'CHED'), 0.001);
        $this->assertEqualsWithDelta($patty - 1 + 1, $this->qty('MAIN', 'KIT', 'PATTY'), 0.001, 'the recipe takes one patty and the swap puts one back');
    }
}
