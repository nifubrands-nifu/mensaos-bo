<?php

namespace Tests\Feature;

use App\Models\BrandImage;
use App\Models\ConfigEntry;
use App\Models\Reservation;
use App\Models\Site;
use App\Models\Venue;
use App\Models\VenueTable;
use App\Models\Website;
use App\Services\BookingService;
use App\Services\FloorPlanService;
use App\Services\GuestBrandService;
use App\Services\OnlineBookingService;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Guest floor plan, branding of the booking page and the QR menu / ordering site, and test prints from Back Office. */
class GuestBrandingTest extends TestCase
{
    private Site $site;

    private Venue $area;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->site] = $this->site('GBR', 'Africa/Nairobi');
        $owner = $this->user('owner');
        $cur = OnlineBookingService::settings($this->site);
        app(OnlineBookingService::class)->saveSettings($owner, $this->site, array_merge($cur, ['enabled' => true, 'covers' => 40, 'max_party' => 8, 'min_notice_min' => 0, 'slot_minutes' => 30, 'duration_min' => 90, 'blackout_dates' => '']));
        $this->area = app(BookingService::class)->saveVenue($owner, null, ['site_id' => $this->site->id, 'name' => 'Terrace', 'kind' => 'dining', 'seated_capacity' => 40, 'standing_capacity' => 40, 'online_bookable' => true]);
        $floor = app(FloorPlanService::class);
        foreach ([['T1', 2], ['T2', 2], ['T3', 4]] as $i => [$label, $seats]) {
            $floor->saveTable($owner, null, ['venue_id' => $this->area->id, 'label' => $label, 'seats' => $seats, 'shape' => 'square', 'x' => 20 + $i * 25, 'y' => 40]);
        }
    }

    private function day(): string
    {
        return now('Africa/Nairobi')->addDays(2)->toDateString();
    }

    private function book(array $over = []): array
    {
        return app(OnlineBookingService::class)->book($this->site, $over + ['guest_name' => 'Amina Otieno', 'phone' => '0712 345 678', 'party_size' => 2, 'date' => $this->day(), 'time' => '19:00',
            'venue_id' => $this->area->id, 'key' => bin2hex(random_bytes(10))]);
    }

    private function png(int $w = 300, int $h = 200): string
    {
        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('The GD extension is needed to draw a test picture.');
        }
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 80, 40));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function tid(string $label): int
    {
        return VenueTable::where('venue_id', $this->area->id)->where('label', $label)->value('id');
    }

    // ------------------------------------------------------------------ floor plan for guests

    public function test_the_guest_floor_plan_lists_tables_and_marks_taken_ones(): void
    {
        $this->book(['table_ids' => [$this->tid('T1')]]);
        $j = $this->getJson(route('book.floor', 'GBR').'?venue_id='.$this->area->id.'&date='.$this->day().'&time=19:00')->assertOk()->json();
        $this->assertTrue($j['enabled']);
        $by = collect($j['tables'])->keyBy('label');
        $this->assertFalse($by['T1']['free']);
        $this->assertTrue($by['T2']['free']);
        $this->assertSame(4, $by['T3']['seats']);
        $later = $this->getJson(route('book.floor', 'GBR').'?venue_id='.$this->area->id.'&date='.$this->day().'&time=22:00')->json();
        $this->assertTrue(collect($later['tables'])->every(fn ($t) => $t['free']), 'after the stay ends the table is free again');
    }

    public function test_the_floor_plan_shows_as_soon_as_a_date_is_picked_before_any_area_or_time(): void
    {
        $j = $this->getJson(route('book.floor', 'GBR').'?date='.$this->day())->assertOk()->json();
        $this->assertTrue($j['enabled']);
        $this->assertFalse($j['time_chosen']);
        $this->assertSame([], $j['tables'], 'no single area was chosen yet');
        $area = collect($j['venues'])->firstWhere('id', $this->area->id);
        $this->assertNotNull($area, 'the bookable area is offered with its tables');
        $this->assertNotEmpty($area['tables']);
        $this->assertNull($area['tables'][0]['free'], 'availability is only known once a time is chosen');

        $timed = $this->getJson(route('book.floor', 'GBR').'?date='.$this->day().'&time=19:00')->json();
        $this->assertTrue($timed['time_chosen']);
        $this->assertNotNull(collect($timed['venues'])->firstWhere('id', $this->area->id)['tables'][0]['free']);
    }

    public function test_a_guest_can_book_one_table_or_several_together(): void
    {
        $one = $this->book(['table_ids' => [$this->tid('T3')], 'party_size' => 3])['reservation'];
        $this->assertSame('T3', $one->table_label);
        $this->assertSame([$this->tid('T3')], $one->tables()->pluck('venue_tables.id')->all());

        $two = $this->book(['table_ids' => [$this->tid('T1'), $this->tid('T2')], 'party_size' => 4, 'time' => '12:00'])['reservation'];
        $this->assertSame('T1 + T2', $two->table_label);
        $this->assertSame(2, $two->tables()->count());
        $this->assertSame($this->tid('T1'), (int) $two->table_id);
    }

    public function test_a_table_cannot_be_booked_twice_or_be_too_small_and_none_is_still_fine(): void
    {
        $this->book(['table_ids' => [$this->tid('T1'), $this->tid('T2')], 'party_size' => 4]);
        try {
            $this->book(['table_ids' => [$this->tid('T2')], 'party_size' => 2]);
            $this->fail('the second guest should not get a table that is held');
        } catch (ApiError $e) {
            $this->assertSame('TABLE_TAKEN', $e->errorCode);
        }
        try {
            $this->book(['table_ids' => [$this->tid('T3')], 'party_size' => 6, 'time' => '13:00']);
            $this->fail('four seats cannot take six guests');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('table_ids', $e->errors());
        }
        $plain = $this->book(['time' => '15:00'])['reservation'];
        $this->assertNull($plain->table_id, 'choosing no table keeps the old behaviour');
        $this->assertSame(0, $plain->tables()->count());
    }

    public function test_the_extra_table_of_a_party_blocks_the_staff_assigning_it_to_someone_else(): void
    {
        $r = $this->book(['table_ids' => [$this->tid('T1'), $this->tid('T2')], 'party_size' => 4])['reservation'];
        $other = app(BookingService::class)->create($this->user('manager'), ['site_id' => $this->site->id, 'venue_id' => $this->area->id, 'guest_name' => 'Walk-in', 'party_size' => 2, 'date' => $this->day(), 'time' => '19:30']);
        $this->expectException(ApiError::class);
        app(FloorPlanService::class)->assign($this->user('manager'), $other, $this->tid('T2'));
        $this->assertNotNull($r);
    }

    public function test_choosing_tables_can_be_switched_off_and_a_made_up_table_is_refused(): void
    {
        $cur = OnlineBookingService::settings($this->site);
        app(OnlineBookingService::class)->saveSettings($this->user('owner'), $this->site, array_merge($cur, ['choose_tables' => false, 'blackout_dates' => '']));
        $this->assertFalse($this->getJson(route('book.floor', 'GBR').'?venue_id='.$this->area->id.'&date='.$this->day().'&time=19:00')->json('enabled'));
        $this->expectException(ValidationException::class);
        $this->book(['table_ids' => [$this->tid('T1')]]);
    }

    public function test_the_booking_page_shows_the_floor_plan_box_and_the_chosen_tables_on_the_manage_page(): void
    {
        $this->get(route('book.form', 'GBR'))->assertOk()->assertSee('Choose your table')->assertSee('id="plan"', false);
        $out = $this->book(['table_ids' => [$this->tid('T1')]]);
        $url = OnlineBookingService::manageUrl($this->site, $out['reservation']);
        $this->get($url)->assertOk()->assertSee('Table:', false)->assertSee('T1');
    }

    // ------------------------------------------------------------------ branding

    public function test_the_booking_page_uses_the_sites_colours_font_and_shape(): void
    {
        $this->actingAs($this->user('owner'))->post(route('bq.online.design'), ['site_id' => $this->site->id, 'design' => ['color' => '#112233', 'accent' => '#00aa55', 'mode' => 'dark', 'font' => 'elegant', 'radius' => 'sharp', 'headline' => 'Dine by the lake', 'show_gallery' => '1']])->assertRedirect();
        $page = $this->get(route('book.form', 'GBR'))->assertOk();
        $page->assertSee('--accent:#00aa55', false)->assertSee('--brand:#112233', false)->assertSee('Dine by the lake')->assertSee('Playfair', false)->assertSee('--r:4px', false)->assertSee('color-scheme:dark', false);
    }

    public function test_a_bad_colour_or_font_falls_back_to_the_defaults(): void
    {
        $clean = GuestBrandService::clean(['color' => 'red;}</style>', 'accent' => 'javascript:x', 'font' => 'comic', 'radius' => 'x', 'mode' => 'x', 'layout' => 'x']);
        $this->assertSame(['#072d59', '#fd6e88', 'modern', 'soft', 'auto', 'list'], [$clean['color'], $clean['accent'], $clean['font'], $clean['radius'], $clean['mode'], $clean['layout']]);
        $this->assertSame('#ffffff', GuestBrandService::inkFor('#112233'));
        $this->assertSame('#070d22', GuestBrandService::inkFor('#ffee88'));
    }

    public function test_logo_cover_and_gallery_are_stored_and_served_on_the_public_page(): void
    {
        $svc = app(GuestBrandService::class);
        $owner = $this->user('owner');
        $logo = $svc->store($owner, 'site', $this->site->id, $this->site->id, 'logo', $this->png(), null);
        $svc->store($owner, 'site', $this->site->id, $this->site->id, 'cover', $this->png(1200, 500), null);
        $g1 = $svc->store($owner, 'site', $this->site->id, $this->site->id, 'gallery', $this->png(), 'The terrace');
        $svc->store($owner, 'site', $this->site->id, $this->site->id, 'gallery', $this->png(), 'The bar');
        $again = $svc->store($owner, 'site', $this->site->id, $this->site->id, 'logo', $this->png(260, 260), null);
        $this->assertSame(1, BrandImage::where('owner_type', 'site')->where('role', 'logo')->count(), 'a new logo replaces the old one');
        $this->assertNotSame($logo->sha1, $again->sha1);

        $this->get(route('book.form', 'GBR'))->assertOk()->assertSee(route('book.image', ['GBR', $again->sha1]), false)->assertSee('The terrace')->assertSee('class="gal"', false);
        $res = $this->get(route('book.image', ['GBR', $g1->sha1]))->assertOk();
        $this->assertSame('image/jpeg', explode(';', (string) $res->headers->get('Content-Type'))[0]);   // gallery photos are re-drawn as JPEG
        $this->assertStringContainsString('immutable', (string) $res->headers->get('Cache-Control'));
    }

    public function test_a_picture_of_one_venue_is_not_served_under_another_venues_address(): void
    {
        [$other] = $this->site('OTH');
        $img = app(GuestBrandService::class)->store($this->user('owner'), 'site', $this->site->id, $this->site->id, 'gallery', $this->png(), null);
        $this->get(route('book.image', ['OTH', $img->sha1]))->assertNotFound();
        $this->assertNotNull($other);
    }

    public function test_only_real_pictures_are_accepted_and_a_gallery_has_a_limit(): void
    {
        $svc = app(GuestBrandService::class);
        $owner = $this->user('owner');
        foreach (['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'not an image at all', ''] as $bad) {
            try {
                $svc->store($owner, 'site', $this->site->id, $this->site->id, 'gallery', $bad, null);
                $this->fail('a non-picture must be refused');
            } catch (ApiError $e) {
                $this->assertContains($e->errorCode, ['IMAGE_TYPE', 'IMAGE_SIZE']);
            }
        }
        for ($i = 0; $i < GuestBrandService::MAX_GALLERY; $i++) {
            $svc->store($owner, 'site', $this->site->id, $this->site->id, 'gallery', $this->png(), null);
        }
        $this->expectException(ApiError::class);
        $svc->store($owner, 'site', $this->site->id, $this->site->id, 'gallery', $this->png(), null);
    }

    public function test_pictures_can_be_added_and_removed_through_the_back_office_screens(): void
    {
        $owner = $this->user('owner');
        $file = UploadedFile::fake()->createWithContent('logo.png', $this->png());
        $this->actingAs($owner)->post(route('bq.brand.upload'), ['site_id' => $this->site->id, 'role' => 'logo', 'image' => $file])->assertRedirect();
        $row = BrandImage::where('role', 'logo')->firstOrFail();
        $this->actingAs($owner)->get(route('bq.online'))->assertOk()->assertSee('Look of the booking page');
        $this->actingAs($owner)->post(route('bq.brand.remove', $row->id).'?site_id='.$this->site->id)->assertRedirect();
        $this->assertSame(0, BrandImage::count());
    }

    public function test_the_qr_menu_and_ordering_site_takes_the_venues_look_and_layout(): void
    {
        $w = Website::create(['site_id' => $this->site->id, 'name' => 'Lake Grill', 'slug' => 'lake-grill', 'mode' => 'qr_menu', 'is_active' => true, 'payments' => ['cash'], 'user_fields' => [], 'rules' => [],
            'design' => GuestBrandService::clean(['color' => '#223344', 'accent' => '#ff8800', 'font' => 'friendly', 'layout' => 'cards', 'radius' => 'round', 'headline' => 'Grilled fresh'])]);
        $img = app(GuestBrandService::class)->store($this->user('owner'), 'website', $w->id, $this->site->id, 'logo', $this->png(), null);
        $page = $this->get('/w/lake-grill')->assertOk();
        $page->assertSee('lay-cards', false)->assertSee('--brand:#223344', false)->assertSee('Nunito', false)->assertSee('Grilled fresh')->assertSee(route('web.brandimg', ['lake-grill', $img->sha1]), false);
        $this->get(route('web.brandimg', ['lake-grill', $img->sha1]))->assertOk();
    }

    public function test_the_guest_website_is_an_installable_app_with_a_manifest_worker_and_icons(): void
    {
        $w = Website::create(['site_id' => $this->site->id, 'name' => 'Lake Grill', 'slug' => 'lake-grill', 'mode' => 'dine_in', 'is_active' => true, 'payments' => ['cash'], 'user_fields' => [], 'rules' => [],
            'design' => GuestBrandService::clean(['color' => '#223344', 'headline' => 'Grilled fresh'])]);
        $page = $this->get('/w/lake-grill')->assertOk();
        $page->assertSee(route('web.manifest', 'lake-grill'), false)->assertSee('apple-mobile-web-app-capable', false)->assertSee(route('web.sw', 'lake-grill'), false);

        $m = $this->get(route('web.manifest', 'lake-grill'))->assertOk()->assertHeader('Content-Type', 'application/manifest+json')->json();
        $this->assertSame('standalone', $m['display']);
        $this->assertSame('/w/lake-grill/', $m['scope']);
        $this->assertSame('#223344', $m['theme_color']);
        $this->assertContains('512x512', array_column($m['icons'], 'sizes'));

        $sw = $this->get(route('web.sw', 'lake-grill'))->assertOk();
        $this->assertStringContainsString('application/javascript', $sw->headers->get('Content-Type'));
        $this->assertStringContainsString("BASE = '/w/lake-grill/'", $sw->getContent());
        $this->assertStringContainsString('fetch', $sw->getContent());

        $this->get(route('web.icon', ['lake-grill', 192]))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/w/lake-grill/icon/100.png')->assertNotFound();
        $w->update(['is_active' => false]);
        $this->get(route('web.manifest', 'lake-grill'))->assertNotFound();
    }

    public function test_the_website_design_tab_saves_the_new_options(): void
    {
        $w = Website::create(['site_id' => $this->site->id, 'name' => 'Lake Grill', 'slug' => 'lake-grill', 'mode' => 'qr_menu', 'is_active' => true, 'payments' => ['cash'], 'user_fields' => [], 'rules' => []]);
        $this->actingAs($this->user('owner'))->post(route('online.update', $w), ['tab' => 'design', 'design' => ['color' => '#101010', 'accent' => '#abcdef', 'mode' => 'light', 'font' => 'classic', 'radius' => 'soft', 'layout' => 'grid', 'show_gallery' => '0']])->assertRedirect();
        $d = $w->refresh()->design;
        $this->assertSame(['#101010', '#abcdef', 'light', 'classic', 'grid', false], [$d['color'], $d['accent'], $d['mode'], $d['font'], $d['layout'], $d['show_gallery']]);
        $this->actingAs($this->user('owner'))->get(route('online.edit', [$w, 'tab' => 'design']))->assertOk()->assertSee('Pictures')->assertSee('Two-column picture grid');
    }

    // ------------------------------------------------------------------ test print from Back Office

    private function printer(string $code): void
    {
        ConfigEntry::create(['entity' => 'device', 'code' => $code, 'name' => 'Printer '.$code, 'data' => ['type' => 'printer', 'driver' => 'escpos-network', 'host' => '10.0.0.5', 'port' => 9100], 'is_active' => true, 'revision' => 1, 'site_ids' => []]);
    }

    public function test_test_print_all_queues_one_command_for_each_printer_of_the_site(): void
    {
        $this->printer('DEV-A');
        $this->printer('DEV-B');
        ConfigEntry::create(['entity' => 'device', 'code' => 'DEV-S', 'name' => 'Scale', 'data' => ['type' => 'scale'], 'is_active' => true, 'revision' => 1, 'site_ids' => []]);
        $this->actingAs($this->user('owner'))->post(route('tools.testall'), ['site_id' => $this->site->id])->assertRedirect()->assertSessionHas('ok');
        $this->assertEqualsCanonicalizing(['DEV-A', 'DEV-B'], DB::table('device_commands')->where('command', 'test')->pluck('device_code')->all());
    }

    public function test_test_this_route_prints_on_the_printer_duplicates_and_backup_of_a_production_place(): void
    {
        foreach (['DEV-A', 'DEV-B', 'DEV-C'] as $c) {
            $this->printer($c);
        }
        ConfigEntry::create(['entity' => 'place_setup', 'code' => 'PS-KITCHEN', 'name' => 'Kitchen route', 'data' => ['target' => 'place', 'place' => 'KITCHEN', 'printer' => 'DEV-A', 'printer_duplicates' => ['DEV-B'], 'backup_printer' => 'DEV-C'], 'is_active' => true, 'revision' => 1, 'site_ids' => []]);
        $this->actingAs($this->user('owner'))->post(route('tools.testsetup', 'PS-KITCHEN'), ['site_id' => $this->site->id])->assertRedirect()->assertSessionHas('ok');
        $this->assertEqualsCanonicalizing(['DEV-A', 'DEV-B', 'DEV-C'], DB::table('device_commands')->pluck('device_code')->all());
    }

    public function test_the_device_list_offers_a_test_print_button(): void
    {
        $this->printer('DEV-A');
        $this->actingAs($this->user('owner'))->get(route('config.index', 'device'))->assertOk()->assertSee(route('tools.test', 'DEV-A'), false);
    }

    public function test_a_user_who_may_only_view_cannot_queue_a_test_print(): void
    {
        $this->printer('DEV-A');
        $viewer = $this->user('viewer');
        $this->actingAs($viewer)->post(route('tools.testall'), ['site_id' => $this->site->id])->assertForbidden();
        $this->assertSame(0, DB::table('device_commands')->count());
    }
}
