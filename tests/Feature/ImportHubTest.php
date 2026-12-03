<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Models\Customer;
use App\Models\StockItem;
use App\Services\Imports\ImportHub;
use Tests\TestCase;

class ImportHubTest extends TestCase
{
    public function test_a_preview_writes_nothing_and_apply_imports_the_good_rows_and_reports_the_bad(): void
    {
        $o = $this->user();
        $hub = app(ImportHub::class);
        $csv = "code,name,unit,reorder_level\nFLOUR-01,Flour white,kg,20\nEGG-01,Eggs,each,5\nBAD-01,Mystery,furlong,1\n";

        $p = $hub->run($o, 'items', $csv, [], false);
        $this->assertSame(['new' => 2, 'update' => 0, 'skip' => 0, 'error' => 1], $p['counts']);
        $this->assertSame(0, StockItem::count());                                   // a preview is rolled back

        $a = $hub->run($o, 'items', $csv, [], true);
        $this->assertSame(2, StockItem::count());
        $this->assertSame(2, $a['counts']['new']);
        $again = $hub->run($o, 'items', $csv, [], true);
        $this->assertSame(2, $again['counts']['skip']);                             // running a file twice is safe
        $this->assertSame(2, StockItem::count());
    }

    public function test_products_create_missing_categories_and_recipes_and_prices_follow(): void
    {
        $o = $this->user();
        $hub = app(ImportHub::class);
        $hub->run($o, 'items', "code,name,unit\nFLOUR-01,Flour,kg\nEGG-01,Eggs,each\n", [], true);
        $r = $hub->run($o, 'products', "sku,name,category,course\nITM-0001,Lemon cake,Desserts,Dessert\nITM-0002,Latte,Drinks,Beverages\n", [], true);
        $this->assertSame(2, $r['counts']['new']);
        $this->assertTrue(ConfigEntry::where('entity', 'category')->where('name', 'Desserts')->exists());
        $this->assertTrue(ConfigEntry::where('entity', 'item')->where('code', 'ITM-0001')->exists());

        $rec = $hub->run($o, 'recipes', "sku,ingredient_code,qty,size,prep,cook,pack\nITM-0001,FLOUR-01,0.2,,10,25,\nITM-0001,EGG-01,0.1,,,,\nITM-9999,EGG-01,1,,,,\n", [], true);
        $this->assertSame(1, $rec['counts']['update']);
        $this->assertSame(1, $rec['counts']['error']);

        $this->entry($o, 'price_list', ['code' => 'STD', 'name' => 'Standard', 'is_default' => true, 'priority' => 0]);
        $pr = $hub->run($o, 'menu_prices', "sku,size,price\nITM-0001,,450\nITM-0002,,320\n", ['price_list' => 'STD'], true);
        $this->assertSame(2, $pr['counts']['new']);
        $pr2 = $hub->run($o, 'menu_prices', "sku,size,price\nITM-0001,,450\nITM-0002,,350\n", ['price_list' => 'STD'], true);
        $this->assertSame([1, 1], [$pr2['counts']['skip'], $pr2['counts']['update']]);
    }

    public function test_customers_import_and_the_screen_needs_the_permission(): void
    {
        $o = $this->user();
        $res = app(ImportHub::class)->run($o, 'customers', "display_name,type,phone,email\nAmina Yusuf,person,0712345678,amina@example.com\n", [], true);
        $this->assertSame(1, $res['counts']['new']);
        $this->assertSame(1, Customer::count());

        $viewer = $this->user('viewer');
        $this->assertNotSame(200, $this->actingAs($viewer)->post('/imports/products', ['csv' => "sku,name\nA,B"])->getStatusCode());
        $this->assertFalse(ConfigEntry::where('entity', 'item')->where('code', 'A')->exists());
        $this->actingAs($o)->get('/imports')->assertOk()->assertSee('Master data imports');
        $this->actingAs($o)->get('/imports/items/template')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->actingAs($o)->post('/imports/items', ['csv' => "code,name,unit\nX-1,Thing,each\n"])->assertOk()->assertSee('preview, nothing saved yet');
        $this->assertSame(0, StockItem::count());
    }
}
