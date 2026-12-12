<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Models\MenuImage;
use App\Support\Canonical;
use App\Services\ConfigService;
use App\Services\MenuImageService;
use App\Services\PackageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** POS look and feel: pictures, button colours, quick menus and themes set in the back office. */
class MenuLookTest extends TestCase
{
    use RefreshDatabase;

    private function save(string $entity, array $in, ?ConfigEntry $e = null, ?string $file = null): \Illuminate\Testing\TestResponse
    {
        $u = $this->user('owner');
        if ($entity === 'item' && empty($in['production_place'])) {
            ConfigEntry::firstOrCreate(['entity' => 'production_place', 'code' => 'COUNTER'], ['name' => 'Counter', 'data' => [], 'is_active' => true, 'revision' => 1]);
            $in['production_place'] = 'COUNTER';
        }
        $files = $file ? [$file => UploadedFile::fake()->image('p.png', 1200, 500)] : [];

        return $this->actingAs($u)->call($e ? 'PUT' : 'POST', $e ? route('config.update', [$entity, $e]) : route('config.store', $entity), $in + ($e ? ['revision' => $e->revision] : []), [], $files);
    }

    public function test_a_category_picture_is_cropped_to_4_3_stored_once_and_shipped_in_the_package(): void
    {
        $this->save('category', ['code' => 'CAT-1', 'name' => 'Pizza', 'color' => '#C0392B'], null, 'image')->assertRedirect();
        $e = ConfigEntry::where('entity', 'category')->firstOrFail();
        $sha = $e->data['image'];
        $this->assertMatchesRegularExpression('/^[a-f0-9]{40}$/', $sha);
        $this->assertSame('#c0392b', $e->data['color'], 'colours are stored lower case');
        $img = MenuImage::findOrFail($sha);
        $this->assertSame([MenuImageService::W, MenuImageService::H], [$img->width, $img->height]);
        $this->assertLessThan(120000, $img->bytes);

        // Re-saving with no new file keeps the picture; the image is not duplicated.
        $this->save('category', ['name' => 'Pizza', 'color' => '#c0392b'], $e)->assertRedirect();
        $this->assertSame($sha, $e->refresh()->data['image']);
        $this->assertSame(1, MenuImage::count());

        $snap = app(PackageService::class)->snapshot();
        $this->assertSame([$sha], array_column($snap['menu_image'], 'code'));
        $this->assertStringStartsWith('data:image/jpeg;base64,', $snap['menu_image'][0]['data']['image']);

        // Removing it takes it out of the package.
        $this->save('category', ['name' => 'Pizza', 'color' => '#c0392b', 'image_remove' => '1'], $e->refresh())->assertRedirect();
        $this->assertNull($e->refresh()->data['image']);
        $this->assertArrayNotHasKey('menu_image', app(PackageService::class)->snapshot());
    }

    public function test_a_file_that_is_not_a_picture_is_refused(): void
    {
        $u = $this->user('owner');
        $bad = UploadedFile::fake()->createWithContent('x.png', '<svg onload="alert(1)"></svg>');
        $this->actingAs($u)->post(route('config.store', 'item'), ['code' => 'ITM-1', 'name' => 'Cake'], ['image' => $bad])->assertSessionHasErrors();
        $this->assertSame(0, ConfigEntry::where('entity', 'item')->count());
        $this->assertSame(0, MenuImage::count());
    }

    public function test_colours_must_be_real_hex_colours(): void
    {
        $this->save('item', ['code' => 'ITM-1', 'name' => 'Cake', 'color' => 'red'])->assertSessionHasErrors('color');
        $this->save('item', ['code' => 'ITM-2', 'name' => 'Tea', 'color' => '#abc'])->assertRedirect();
        $this->assertSame('#aabbcc', ConfigEntry::where('code', 'ITM-2')->firstOrFail()->data['color']);
    }

    public function test_a_quick_menu_needs_items_and_a_short_unique_name(): void
    {
        $u = $this->user('owner');
        $this->entry($u, 'item', ['code' => 'ITM-1', 'name' => 'Cake']);
        $this->save('quick_menu', ['code' => 'QM-1', 'name' => 'Favourites'])->assertSessionHasErrors('items');
        $this->save('quick_menu', ['code' => 'QM-1', 'name' => str_repeat('x', 31), 'items' => ['ITM-1']])->assertSessionHasErrors('name');
        $this->save('quick_menu', ['code' => 'QM-1', 'name' => 'Favourites', 'items' => ['ITM-1']])->assertRedirect();
        $this->save('quick_menu', ['code' => 'QM-2', 'name' => 'favourites', 'items' => ['ITM-1']])->assertSessionHasErrors('name');
        $this->save('quick_menu', ['code' => 'QM-3', 'name' => 'Ghost', 'items' => ['ITM-404']])->assertSessionHasErrors('items');
    }

    public function test_only_one_theme_per_site_and_unreadable_text_is_refused(): void
    {
        $this->site('A');
        $theme = ['preset' => 'classic', 'button_shape' => 'rounded', 'text_size' => 'normal', 'tile_size' => 'normal', 'item_style' => 'picture', 'font' => 'default'];
        $this->save('theme', ['code' => 'THM-1', 'name' => 'House'] + $theme)->assertRedirect();
        $this->save('theme', ['code' => 'THM-2', 'name' => 'Other'] + $theme)->assertSessionHasErrors('preset');
        $this->save('theme', ['code' => 'THM-3', 'name' => 'Site A', 'site_ids' => [\App\Models\Site::first()->id]] + $theme)->assertRedirect();   // a site's own theme beats the shared one
        $this->save('theme', ['code' => 'THM-4', 'name' => 'Grey', 'background' => '#777777', 'text' => '#808080', 'site_ids' => [\App\Models\Site::first()->id + 99]] + $theme)->assertSessionHasErrors();
        $this->assertGreaterThan(7.0, ConfigService::contrast('#ffffff', '#000000'));
        $this->assertLessThan(1.5, ConfigService::contrast('#777777', '#808080'));
    }

    public function test_the_package_a_site_receives_carries_the_picture_and_stays_verifiable(): void
    {
        $u = $this->user('owner');
        [$site] = $this->site('A');
        $this->save('category', ['code' => 'CAT-1', 'name' => 'Pizza'], null, 'image')->assertRedirect();
        $pkg = $this->publish($u);
        $out = app(PackageService::class)->renderFor($site, $pkg);
        $this->assertNotEmpty($out['entities']['menu_image']);
        $this->assertSame(Canonical::checksum($out['entities']), $out['checksum']);
    }

    public function test_viewing_a_picture_needs_the_config_permission(): void
    {
        $this->save('category', ['code' => 'CAT-1', 'name' => 'Pizza'], null, 'image');
        $sha = ConfigEntry::where('entity', 'category')->firstOrFail()->data['image'];
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get(route('menu-images.show', $sha))->assertRedirect();   // not signed in
        $this->actingAs($this->user('owner'))->get(route('menu-images.show', $sha))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($this->user('owner'))->get(route('menu-images.show', str_repeat('0', 40)))->assertStatus(404);
    }

    public function test_an_upsell_rule_needs_a_trigger_a_suggestion_and_a_message_that_fits(): void
    {
        $u = $this->user('owner');
        $this->entry($u, 'item', ['code' => 'ITM-1', 'name' => 'Burger']);
        $this->entry($u, 'item', ['code' => 'ITM-2', 'name' => 'Fries']);
        $this->save('upsell', ['code' => 'UPS-1', 'name' => 'Fries with burger', 'suggest_items' => ['ITM-2']])->assertSessionHasErrors('trigger_items');
        $this->save('upsell', ['code' => 'UPS-1', 'name' => 'Fries with burger', 'trigger_items' => ['ITM-1']])->assertSessionHasErrors('suggest_items');
        $this->save('upsell', ['code' => 'UPS-1', 'name' => 'Fries with burger', 'trigger_items' => ['ITM-1'], 'suggest_items' => ['ITM-1']])->assertSessionHasErrors('suggest_items');
        $this->save('upsell', ['code' => 'UPS-1', 'name' => 'Fries with burger', 'message' => 'Would you like fries with that?', 'trigger_items' => ['ITM-1'], 'suggest_items' => ['ITM-2'], 'weekdays' => ['FRI', 'SAT']])->assertRedirect();
        $e = ConfigEntry::where('entity', 'upsell')->firstOrFail();
        $this->assertSame(['ITM-2'], $e->data['suggest_items']);
        $this->save('upsell', ['code' => 'UPS-2', 'name' => 'FRIES WITH BURGER', 'trigger_categories' => ['CAT-1'], 'suggest_items' => ['ITM-2']])->assertSessionHasErrors('name');
    }
}
