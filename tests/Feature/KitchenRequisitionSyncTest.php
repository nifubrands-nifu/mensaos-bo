<?php

namespace Tests\Feature;

use App\Models\StockItem;
use App\Models\Storage;
use App\Models\StorageRequisition;
use Tests\TestCase;

/** The kitchen screen asks for stock from a cost storage into a revenue storage, through the till's connection. */
class KitchenRequisitionSyncTest extends TestCase
{
    private function setUpStores(int $siteId): array
    {
        $store = Storage::create(['site_id' => $siteId, 'code' => 'MAIN', 'name' => 'Main store', 'kind' => 'store', 'purpose' => 'cost', 'is_default' => false, 'is_active' => true]);
        $kitchen = Storage::create(['site_id' => $siteId, 'code' => 'KIT', 'name' => 'Kitchen', 'kind' => 'kitchen', 'purpose' => 'revenue', 'is_default' => false, 'is_active' => true]);
        $item = StockItem::create(['code' => 'TOM', 'name' => 'Tomatoes', 'unit' => 'kg', 'is_active' => true]);

        return [$store, $kitchen, $item];
    }

    public function test_the_options_list_this_sites_storages_and_items(): void
    {
        [$site, $token] = $this->site();
        $this->setUpStores($site->id);
        $r = $this->getJson('/api/v1/sync/requisition/options', $this->bearer($token))->assertOk();
        $this->assertContains('KIT', array_column($r->json('storages'), 'code'));
        $this->assertContains('TOM', array_column($r->json('items'), 'code'));
    }

    public function test_a_request_is_made_once_and_waits_for_approval(): void
    {
        [$site, $token] = $this->site();
        [$store, $kitchen, $item] = $this->setUpStores($site->id);
        $body = ['key' => 'k1', 'by' => 'Chef', 'from_storage_id' => $store->id, 'to_storage_id' => $kitchen->id, 'lines' => [['stock_item_id' => $item->id, 'qty' => 5]]];
        $a = $this->postJson('/api/v1/sync/requisitions', $body, $this->bearer($token))->assertOk()->assertJsonPath('status', 'requested');
        $b = $this->postJson('/api/v1/sync/requisitions', $body, $this->bearer($token))->assertOk();   // the till retried: same key
        $this->assertSame($a->json('number'), $b->json('number'));
        $this->assertSame(1, StorageRequisition::count());
    }

    public function test_the_wrong_direction_or_no_lines_is_refused(): void
    {
        [$site, $token] = $this->site();
        [$store, $kitchen, $item] = $this->setUpStores($site->id);
        // asking for stock into a cost storage is not a requisition
        $this->postJson('/api/v1/sync/requisitions', ['key' => 'k2', 'by' => 'Chef', 'from_storage_id' => $kitchen->id, 'to_storage_id' => $store->id, 'lines' => [['stock_item_id' => $item->id, 'qty' => 1]]], $this->bearer($token))->assertStatus(422);
        $this->postJson('/api/v1/sync/requisitions', ['key' => 'k3', 'by' => 'Chef', 'from_storage_id' => $store->id, 'to_storage_id' => $kitchen->id, 'lines' => []], $this->bearer($token))->assertStatus(422);
        $this->assertSame(0, StorageRequisition::count());
    }
}
