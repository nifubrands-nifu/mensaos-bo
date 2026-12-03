<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Services\PackageService;
use App\Services\SiteMenuService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 11j: per-site availability and price overrides, edited from one grid per site. */
class SiteMenuTest extends TestCase
{
    private function items($o): void
    {
        $this->entry($o, 'item', ['code' => 'tea', 'name' => 'Tea']);
        $this->entry($o, 'item', ['code' => 'latte', 'name' => 'Latte']);
    }

    public function test_the_grid_switches_items_off_and_on_and_sets_prices_for_one_site_only(): void
    {
        $o = $this->user('owner');
        $this->items($o);
        [$a] = $this->site('AAA');
        [$b] = $this->site('BBB');
        $svc = app(SiteMenuService::class);

        $r = $svc->save($o, $a, ['TEA' => ['available' => false, 'price' => ''], 'LATTE' => ['available' => true, 'price' => 'Large=5, Small=3']]);
        $this->assertSame(['off' => 1, 'back_on' => 0, 'prices' => 2], $r);
        $off = ConfigEntry::where('entity', 'item_availability')->firstOrFail();
        $this->assertSame([$a->id], $off->site_ids);
        $this->assertFalse($off->data['available']);
        $this->assertSame(2, ConfigEntry::where('entity', 'price_override')->get()->filter(fn ($r) => $r->site_ids === [$a->id])->count());
        $this->assertSame([], collect($svc->grid($b)['items'])->where('available', false)->all());   // site B is untouched
        $this->assertSame('Large=5, Small=3', collect($svc->grid($a)['items'])->firstWhere('code', 'LATTE')['price']);

        // switching back on and clearing a price retires the rows instead of deleting them
        $r = $svc->save($o, $a, ['TEA' => ['available' => true, 'price' => ''], 'LATTE' => ['available' => true, 'price' => 'Large=5']]);
        $this->assertSame(['off' => 0, 'back_on' => 1, 'prices' => 1], $r);
        $this->assertFalse((bool) ConfigEntry::where('entity', 'item_availability')->firstOrFail()->is_active);
        $this->assertSame(1, ConfigEntry::where('entity', 'price_override')->where('is_active', true)->count());
        $again = $svc->save($o, $a, ['TEA' => ['available' => true, 'price' => ''], 'LATTE' => ['available' => true, 'price' => 'Large=5']]);
        $this->assertSame(['off' => 0, 'back_on' => 0, 'prices' => 0], $again);
    }

    public function test_bad_prices_are_refused_and_site_limited_users_cannot_touch_other_sites(): void
    {
        $o = $this->user('owner');
        $this->items($o);
        [$a] = $this->site('AAA');
        [$b] = $this->site('BBB');
        try {
            app(SiteMenuService::class)->save($o, $a, ['TEA' => ['available' => true, 'price' => 'cheap']]);
            $this->fail('bad price');
        } catch (ValidationException) {
            $this->assertSame(0, ConfigEntry::where('entity', 'price_override')->count());
        }
        $m = $this->user('manager', ['all_sites' => false]);
        $m->sites()->sync([$a->id]);
        $this->expectException(ApiError::class);
        app(SiteMenuService::class)->save($m, $b, ['TEA' => ['available' => false, 'price' => '']]);
    }

    public function test_the_page_renders_and_a_package_with_a_dangling_override_is_refused(): void
    {
        $o = $this->user('owner');
        $this->items($o);
        [$a] = $this->site('AAA');
        $this->actingAs($o)->get('/catalog/site-menu')->assertOk()->assertSee('Tea', false);
        $this->actingAs($o)->post('/catalog/site-menu', ['site' => $a->id, 'codes' => ['TEA', 'LATTE'], 'available' => ['LATTE' => '1'], 'price' => ['TEA' => '', 'LATTE' => '4.5']])->assertRedirect();
        $this->assertSame(1, ConfigEntry::where('entity', 'item_availability')->where('is_active', true)->count());   // Tea unticked
        $this->assertSame(1, ConfigEntry::where('entity', 'price_override')->count());
        ConfigEntry::where('entity', 'item')->where('code', 'TEA')->update(['is_active' => false]);   // behind the editor's back
        $this->expectException(ApiError::class);
        app(PackageService::class)->build($o);
    }
}
