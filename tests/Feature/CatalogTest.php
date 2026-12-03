<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Services\CatalogImport;
use App\Services\ConfigService;
use App\Services\PackageService;
use App\Services\PriceListService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 11g: categories that nest to any depth, items listed in categories, and the one-time import from a POS. */
class CatalogTest extends TestCase
{
    private function tree($o): void
    {
        $this->entry($o, 'category', ['code' => 'drinks', 'name' => 'Drinks']);
        $this->entry($o, 'category', ['code' => 'alcoholic', 'name' => 'Alcoholic', 'parent' => 'DRINKS']);
        $this->entry($o, 'category', ['code' => 'soft', 'name' => 'Non Alcoholic', 'parent' => 'DRINKS']);
        $this->entry($o, 'category', ['code' => 'beers', 'name' => 'Beers', 'parent' => 'ALCOHOLIC']);
    }

    public function test_categories_nest_to_any_depth_and_the_parent_list_shows_the_whole_tree(): void
    {
        $o = $this->user('owner');
        $this->tree($o);
        $this->assertSame(['DRINKS' => 'Drinks', 'ALCOHOLIC' => 'Drinks > Alcoholic', 'BEERS' => 'Drinks > Alcoholic > Beers', 'SOFT' => 'Drinks > Non Alcoholic'], ConfigService::categoryPaths());

        // when editing Drinks, it and everything under it are not offered as its parent
        $drinks = ConfigEntry::where('entity', 'category')->where('code', 'DRINKS')->firstOrFail();
        $this->assertSame([], array_keys(ConfigService::categoryPaths($drinks)));
        $alc = ConfigEntry::where('entity', 'category')->where('code', 'ALCOHOLIC')->firstOrFail();
        $this->assertSame(['DRINKS', 'SOFT'], array_keys(ConfigService::categoryPaths($alc)));

        $svc = app(ConfigService::class);
        foreach ([['parent' => 'BEERS'], ['parent' => 'DRINKS']] as $bad) {
            try {
                $svc->save($o, 'category', $drinks, ['name' => 'Drinks'] + $bad);
                $this->fail('made a loop or a self-parent');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('parent', $e->errors());
            }
        }
        try {
            $this->entry($o, 'category', ['code' => 'beers2', 'name' => 'beers', 'parent' => 'ALCOHOLIC']);
            $this->fail('duplicate sibling name accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }
        $this->entry($o, 'category', ['code' => 'beers-top', 'name' => 'Beers']);   // same name at another level is fine
        try {
            $this->entry($o, 'category', ['code' => 'ghost', 'name' => 'Ghost', 'parent' => 'NOPE']);
            $this->fail('unknown parent accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('parent', $e->errors());
        }

        $page = $this->actingAs($o)->get('/config/category/new')->assertOk();
        $page->assertSee('Top level (no parent)', false)->assertSee('Drinks &gt; Alcoholic &gt; Beers', false);
        $this->actingAs($o)->get('/config/category')->assertOk()->assertSee('Beers');
    }

    public function test_retiring_needs_the_branch_to_be_empty_and_items_need_real_categories(): void
    {
        $o = $this->user('owner');
        $this->tree($o);
        $this->entry($o, 'item', ['code' => 'lager', 'name' => 'Lager', 'categories' => ['beers', 'SOFT'], 'course' => 'Beverages']);
        $svc = app(ConfigService::class);
        $row = fn ($c) => ConfigEntry::where('entity', 'category')->where('code', $c)->firstOrFail();

        try {
            $svc->toggle($o, $row('DRINKS'));
            $this->fail('retired a category that has children');
        } catch (ApiError $e) {
            $this->assertSame('CATEGORY_HAS_CHILDREN', $e->errorCode);
        }
        try {
            $svc->toggle($o, $row('BEERS'));
            $this->fail('retired a category that has items');
        } catch (ApiError $e) {
            $this->assertSame('CATEGORY_HAS_ITEMS', $e->errorCode);
        }
        $item = ConfigEntry::where('entity', 'item')->firstOrFail();
        $this->assertSame(['BEERS', 'SOFT'], $item->data['categories']);
        $svc->toggle($o, $item);                         // retire the item
        $svc->toggle($o, $row('BEERS'));                 // now the empty leaf can go
        $this->assertFalse($row('BEERS')->is_active);
        try {
            $svc->toggle($o, $item);                     // back on: fine, but it may not be listed in a retired category via a new save
            $this->entry($o, 'item', ['code' => 'stout', 'name' => 'Stout', 'categories' => ['BEERS']]);
            $this->fail('listed an item in a retired category');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('categories', $e->errors());
        }
        try {
            $this->entry($o, 'item', ['code' => 'chips1', 'name' => 'Chips', 'course' => 'Main']);
            $this->entry($o, 'item', ['code' => 'chips2', 'name' => 'chips', 'course' => 'Main']);
            $this->fail('duplicate item name accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }
    }

    public function test_the_catalog_travels_in_packages_and_a_broken_tree_stops_publishing(): void
    {
        $o = $this->user('owner');
        $this->tree($o);
        $this->entry($o, 'item', ['code' => 'lager', 'name' => 'Lager', 'categories' => ['BEERS'], 'position' => 3]);
        $pkg = app(PackageService::class)->build($o);
        $this->assertCount(4, $pkg->payload['entities']['category']);
        $this->assertSame('ALCOHOLIC', collect($pkg->payload['entities']['category'])->firstWhere('code', 'BEERS')['data']['parent']);
        $this->assertSame(['BEERS'], $pkg->payload['entities']['item'][0]['data']['categories']);

        ConfigEntry::where('entity', 'category')->where('code', 'ALCOHOLIC')->update(['is_active' => false]);   // behind the editor's back
        $this->expectException(ApiError::class);
        app(PackageService::class)->build($o);
    }

    public function test_importing_a_pos_menu_builds_the_tree_items_and_prices_and_is_safe_to_repeat(): void
    {
        $o = $this->user('owner');
        $file = ['format' => CatalogImport::FORMAT,
            'size_scales' => [['code' => 'drink3', 'name' => 'Drink sizes', 'sizes' => [['name' => 'Small', 'default' => false], ['name' => 'Large', 'default' => true]]]],
            'modifier_groups' => [['code' => 'ice', 'name' => 'Ice', 'min' => 0, 'max' => 1, 'optional_for_all' => false, 'options' => [['name' => 'No ice', 'price' => 0, 'default' => false], ['name' => 'Extra ice', 'price' => 0.5, 'default' => false]]]],
            'price_lists' => [['code' => 'standard', 'name' => 'Standard', 'default' => true, 'priority' => 0, 'days' => [], 'from' => null, 'to' => null]],
            'categories' => [
                ['code' => 'beers', 'name' => 'Beers', 'parent' => 'alcoholic', 'position' => 0, 'color' => null, 'light' => false],   // child listed before its parent on purpose
                ['code' => 'alcoholic', 'name' => 'Alcoholic', 'parent' => 'drinks', 'position' => 0, 'color' => '#aa0000', 'light' => false],
                ['code' => 'drinks', 'name' => 'Drinks', 'parent' => null, 'position' => 1, 'color' => null, 'light' => true],
            ],
            'items' => [
                ['sku' => 'lager', 'name' => 'Lager', 'categories' => ['beers'], 'position' => 2, 'course' => 'Beverages', 'allergens' => ['gluten'], 'size_scale' => 'drink3', 'modifier_groups' => ['ice'], 'prices' => ['standard' => ['Small' => 3, 'Large' => 5]]],
                ['sku' => 'lemon-cake', 'name' => 'Lemon cake', 'categories' => [], 'prices' => ['standard' => 6.5]],
                ['sku' => 'bad item!', 'name' => 'Lager', 'categories' => ['beers'], 'prices' => []],   // duplicate name: reported, not made
            ]];
        $r = app(CatalogImport::class)->run($o, $file);
        $this->assertSame(['size_scales' => 1, 'modifier_groups' => 1, 'price_lists' => 1, 'categories' => 3, 'items' => 2, 'prices' => 3], $r['created']);
        $this->assertCount(1, $r['skipped']);
        $this->assertSame(['DRINKS' => 'Drinks', 'ALCOHOLIC' => 'Drinks > Alcoholic', 'BEERS' => 'Drinks > Alcoholic > Beers'], ConfigService::categoryPaths());
        $this->assertStringContainsString('lager, Large, 5', app(PriceListService::class)->toText(ConfigEntry::where('entity', 'price_list')->firstOrFail()));

        $again = app(CatalogImport::class)->run($o, $file);
        $this->assertSame(['size_scales' => 0, 'modifier_groups' => 0, 'price_lists' => 0, 'categories' => 0, 'items' => 0, 'prices' => 0], $again['created']);
        $this->assertSame(2, ConfigEntry::where('entity', 'item')->count());
        $lager = ConfigEntry::where('entity', 'item')->where('code', 'LAGER')->firstOrFail();
        $this->assertSame('DRINK3', $lager->data['size_scale']);
        $this->assertSame(['ICE'], $lager->data['modifier_groups']);

        $this->expectException(ApiError::class);
        app(CatalogImport::class)->run($o, ['format' => 'something-else']);
    }

    public function test_a_blank_code_gets_the_next_number_and_numbers_are_never_reused(): void
    {
        $o = $this->user('owner');
        $a = $this->entry($o, 'category', ['name' => 'Drinks']);
        $b = $this->entry($o, 'category', ['name' => 'Food', 'code' => '']);
        $this->assertSame(['CAT-0001', 'CAT-0002'], [$a->code, $b->code]);
        $this->entry($o, 'category', ['name' => 'Odd one', 'code' => 'cat-0007']);   // typed by hand, in the same run
        $c = $this->entry($o, 'category', ['name' => 'Snacks']);
        $this->assertSame('CAT-0008', $c->code);
        app(ConfigService::class)->toggle($o, $c);                                       // retired: its number stays taken
        $this->assertSame('CAT-0009', $this->entry($o, 'category', ['name' => 'Desserts'])->code);
        $this->assertSame('MY-CODE', $this->entry($o, 'category', ['name' => 'Mine', 'code' => 'my-code'])->code);   // a typed code outside the run is kept as typed

        $this->assertSame('ITM-0001', $this->entry($o, 'item', ['name' => 'Tea', 'categories' => ['CAT-0001']])->code);
        $this->assertSame('ITM-0002', $this->entry($o, 'item', ['name' => 'Coffee'])->code);   // each kind counts on its own

        $this->assertSame('VAT', $this->entry($o, 'tax', ['name' => 'VAT', 'rate' => 16])->code);   // no prefix for taxes: the name makes the code

        $this->actingAs($o)->get('/config/category/new')->assertOk()->assertSee('Leave blank for CAT-0010', false);
        $this->actingAs($o)->post('/config/item', ['name' => 'Lager', 'course' => 'Beverages', 'production_place' => 'COUNTER'])->assertRedirect();
        $this->assertSame('ITM-0003', ConfigEntry::where('entity', 'item')->where('name', 'Lager')->value('code'));
    }
}
