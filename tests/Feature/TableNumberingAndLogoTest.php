<?php

namespace Tests\Feature;

use App\Models\BrandLogo;
use App\Services\BrandingService;
use App\Services\FloorLabels;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TableNumberingAndLogoTest extends TestCase
{
    private function floor(array $over = []): array
    {
        return $over + ['name' => 'Terrace', 'table_prefix' => 'T', 'first_number' => 1, 'table_count' => 12, 'number_width' => 2, 'seats' => 4, 'shape' => 'square'];
    }

    private function png(int $w = 64, int $h = 64): string
    {
        ob_start();
        imagepng(imagecreatetruecolor($w, $h));

        return (string) ob_get_clean();
    }

    public function test_labels(): void
    {
        $l = FloorLabels::make(['table_prefix' => 'T', 'first_number' => 1, 'table_count' => 12, 'number_width' => 2]);
        $this->assertSame('T01', $l[0]);
        $this->assertSame('T12', $l[11]);
    }

    public function test_a_floor_section_is_saved_and_travels_in_the_package(): void
    {
        $o = $this->user();
        $this->entry($o, 'floor_section', $this->floor());
        $pkg = $this->publish();
        $row = collect($pkg->payload['entities']['floor_section'])->firstWhere('name', 'Terrace');
        $this->assertSame(12, $row['data']['table_count']);
    }

    public function test_overlapping_numbering_is_refused_but_another_prefix_is_fine(): void
    {
        $o = $this->user();
        $this->entry($o, 'floor_section', $this->floor());
        try {
            $this->entry($o, 'floor_section', $this->floor(['name' => 'Garden', 'first_number' => 10]));
            $this->fail('overlap accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('first_number', $e->errors());
        }
        $this->entry($o, 'floor_section', $this->floor(['name' => 'Garden', 'table_prefix' => 'G']));
        $this->assertDatabaseHas('config_entries', ['entity' => 'floor_section', 'name' => 'Garden']);
    }

    public function test_bad_prefix_and_counts_are_refused(): void
    {
        $o = $this->user();
        foreach ([['table_prefix' => 'T-1!'], ['table_prefix' => 'TOOLONGPREFIX'], ['table_count' => 0], ['table_count' => 500], ['first_number' => -1], ['urgent_minutes' => 5, 'flag_minutes' => 10]] as $bad) {
            try {
                $this->entry($o, 'floor_section', $this->floor($bad));
                $this->fail('accepted '.json_encode($bad));
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_logo_is_validated_by_content_not_by_name(): void
    {
        $o = $this->user();
        $svc = app(BrandingService::class);
        foreach ([['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'LOGO_TYPE'], ['not an image', 'LOGO_TYPE'], ['', 'LOGO_SIZE'],
            [$this->png(8, 8), 'LOGO_DIMENSIONS'], [str_repeat('x', BrandingService::MAX_BYTES + 1), 'LOGO_SIZE']] as [$bytes, $code]) {
            try {
                $svc->saveBytes($o, 'pos', $bytes);
                $this->fail("accepted $code case");
            } catch (ApiError $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->assertSame(0, BrandLogo::count());
        $row = $svc->saveBytes($o, 'pos', $this->png());
        $this->assertSame('image/png', $row->mime);
        $this->assertStringStartsWith('data:image/png;base64,', $row->dataUri());
    }

    public function test_pos_logo_goes_out_with_the_next_package_and_a_change_is_a_change(): void
    {
        $o = $this->user();
        $this->entry($o, 'floor_section', $this->floor());
        $p1 = $this->publish();
        $this->assertArrayNotHasKey('branding', $p1->payload['entities']);
        app(BrandingService::class)->saveBytes($o, 'pos', $this->png());
        $p2 = $this->publish();                                   // would throw NO_CHANGES if the logo were not part of the checksum
        $this->assertSame('POS_LOGIN', $p2->payload['entities']['branding'][0]['code']);
        $diff = app(\App\Services\PackageService::class)->diff($p2, $p1);
        $this->assertArrayHasKey('branding', $diff);
    }

    public function test_upload_screen_needs_settings_permission_and_sign_in_page_shows_the_logo(): void
    {
        $viewer = $this->user('viewer');
        $this->actingAs($viewer)->post('/settings/logo/pos', ['logo' => UploadedFile::fake()->createWithContent('l.png', $this->png())])->assertForbidden();
        $owner = $this->user();
        $this->actingAs($owner)->post('/settings/logo/bo', ['logo' => UploadedFile::fake()->createWithContent('l.png', $this->png())])->assertSessionHas('ok');
        $this->actingAs($owner)->post('/settings/logo/pos', ['logo' => UploadedFile::fake()->createWithContent('l.svg', '<svg/>')])->assertSessionHasErrors('logo_pos');
        $this->assertDatabaseHas('brand_logos', ['kind' => 'bo']);
        $this->assertDatabaseMissing('brand_logos', ['kind' => 'pos']);
        auth()->logout();
        $this->get('/login')->assertOk()->assertSee('data:image/png;base64,', false);
        $this->actingAs($owner)->get('/brand/bo')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertDatabaseHas('audit_log', ['action' => 'branding.logo_set']);
    }

    public function test_sign_in_pictures_accept_big_files_and_are_processed(): void
    {
        $o = $this->user();
        $big = imagecreatetruecolor(4000, 3000);
        for ($i = 0; $i < 60; $i++) {
            imagefilledrectangle($big, $i * 60, 0, $i * 60 + 30, 3000, imagecolorallocate($big, $i * 4, 100, 255 - $i * 4));
        }
        ob_start();
        imagepng($big);
        $png = (string) ob_get_clean();
        $row = app(BrandingService::class)->saveBytes($o, 'pos_hero', $png);
        $this->assertSame('image/jpeg', $row->mime);
        $this->assertSame([2560, 1920], [$row->width, $row->height]);              // scaled to 2560 on the long side, ratio kept

        foreach ([[str_repeat('x', BrandingService::MAX_IMAGE_BYTES + 1), 'LOGO_SIZE'], ['<svg xmlns="http://www.w3.org/2000/svg"/>', 'LOGO_TYPE'], [$this->png(64, 64), 'LOGO_DIMENSIONS']] as [$bytes, $code]) {
            try {
                app(BrandingService::class)->saveBytes($o, 'bo_bg', $bytes);
                $this->fail("accepted $code case");
            } catch (ApiError $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
    }

    public function test_the_background_shows_behind_the_sign_in_form_and_the_picture_rides_in_the_package(): void
    {
        $o = $this->user();
        $img = imagecreatetruecolor(800, 600);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        app(BrandingService::class)->saveBytes($o, 'bo_bg', $png);
        $this->get('/login')->assertOk()->assertSee('/brand-bg?v=', false);
        $this->get('/brand-bg')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->entry($o, 'floor_section', $this->floor());
        app(BrandingService::class)->saveBytes($o, 'pos_hero', $png);
        $p = $this->publish();
        $this->assertSame(['POS_LOGIN_IMAGE'], array_column($p->payload['entities']['branding'], 'code'));
    }
}
