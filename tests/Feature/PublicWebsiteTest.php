<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\FinancialAccount;
use App\Models\Site;
use App\Models\TicketType;
use App\Models\Website;
use App\Services\BookingService;
use App\Services\CustomerService;
use App\Services\EventService;
use App\Services\FinanceService;
use App\Services\GuestBrandService;
use App\Services\SiteTemplates;
use App\Services\TicketingService;
use Tests\TestCase;

/** The venue's public website: templates, pages, switches, and the public events list with tickets. */
class PublicWebsiteTest extends TestCase
{
    private function web(array $over = [], array $features = ['site' => true]): Website
    {
        [$site] = $this->site('WEB');

        return Website::create($over + ['name' => 'Savanna Grill', 'slug' => 'savanna', 'mode' => 'delivery', 'site_id' => $site->id, 'is_active' => true, 'payments' => ['cash'], 'template' => 'lenox',
            'features' => $features, 'site_pages' => ['hero_title' => 'Grilled the Kenyan way', 'offers' => [['tag' => 'Lunch', 'title' => 'Nyama combo', 'text' => 'Meat and sides']]]]);
    }

    /** An event with tickets on sale online. */
    private function event(Site $site, string $name = 'Jazz Night', bool $public = true, int $capacity = 50, string $price = '500'): Event
    {
        $m = $this->user('manager');
        $b = app(BookingService::class);
        $v = $b->saveVenue($m, null, ['site_id' => $site->id, 'name' => 'Garden', 'kind' => 'outdoor', 'seated_capacity' => 300, 'standing_capacity' => 500]);
        $c = app(CustomerService::class)->save($m, null, ['type' => 'person', 'display_name' => 'Host '.$name]);
        $ev = app(EventService::class);
        $e = $ev->create($m, ['site_id' => $site->id, 'venue_id' => $v->id, 'customer' => $c->number, 'name' => $name, 'kind' => 'other', 'date' => now()->addDays(3)->format('Y-m-d'), 'start_time' => '19:00', 'end_time' => '23:00', 'guests_expected' => 100]);
        $ev->addLine($m, $e, ['kind' => 'service', 'description' => 'Hire', 'unit_price' => '1000']);
        $ev->issueQuote($m, $e);
        $acct = FinancialAccount::where('site_id', $site->id)->first() ?? app(FinanceService::class)->saveAccount($this->user('accountant'), null, ['site_id' => $site->id, 'name' => 'Online money', 'kind' => 'bank', 'currency' => 'KES', 'opening' => '0', 'is_active' => '1']);
        $t = app(TicketingService::class);
        $t->enable($m, $e->refresh(), true);
        $t->saveType($m, $e->refresh(), null, ['name' => 'General', 'price' => $price, 'capacity' => (string) $capacity, 'per_order_max' => '4']);
        $t->setOnline($m, $e->refresh(), true, $acct->id);
        $public && $t->setListing($m, $e->refresh(), true, 'Live music under the stars');

        return $e->refresh();
    }

    public function test_the_website_pages_show_content_and_follow_the_switches(): void
    {
        $w = $this->web();
        $this->get('/s/savanna')->assertOk()->assertSee('Grilled the Kenyan way')->assertSee('Nyama combo')->assertSee('Order online')->assertSee('data-t="lenox"', false);
        $this->get('/s/savanna/menu')->assertOk()->assertSee('Our menu');
        $this->get('/s/savanna/contact')->assertOk()->assertSee('Find us');
        $this->get('/s/savanna/events')->assertOk();

        $w->update(['features' => ['site' => true, 'menu' => false, 'events' => false, 'order' => false]]);
        $this->get('/s/savanna/menu')->assertNotFound();
        $this->get('/s/savanna/events')->assertNotFound();
        $this->get('/s/savanna')->assertOk()->assertDontSee('Order online');
    }

    public function test_a_site_that_is_not_switched_on_or_is_off_shows_nothing(): void
    {
        $w = $this->web([], []);                    // an ordering link that never became a website
        $this->get('/s/savanna')->assertNotFound();
        $this->get('/w/savanna')->assertOk();       // the ordering page itself is unchanged
        $w->update(['features' => ['site' => true], 'is_active' => false]);
        $this->get('/s/savanna')->assertNotFound();
        $this->get('/s/nobody')->assertNotFound();
    }

    public function test_every_template_renders_and_the_booking_button_needs_online_reservations(): void
    {
        $w = $this->web();
        foreach (array_keys(SiteTemplates::ALL) as $k) {
            $w->update(['template' => $k]);
            $this->get('/s/savanna')->assertOk()->assertSee('data-t="'.$k.'"', false);
        }
        $this->get('/s/savanna')->assertDontSee('Reserve a table');
        \App\Models\Setting::put('online_booking.'.$w->site_id, array_replace(\App\Services\OnlineBookingService::settings($w->site_id), ['enabled' => true]));
        $this->get('/s/savanna')->assertSee('Reserve a table')->assertSee(route('book.form', $w->site->code), false);
    }

    public function test_an_unknown_template_falls_back_and_text_is_escaped(): void
    {
        $w = $this->web(['template' => 'nope', 'site_pages' => ['hero_title' => '<script>alert(1)</script>']]);
        $this->get('/s/savanna')->assertOk()->assertSee('data-t="classic"', false)->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_the_events_page_lists_only_public_ticketed_future_events(): void
    {
        $w = $this->web();
        $this->event($w->site, 'Jazz Night');
        $this->event($w->site, 'Private Wedding', false);
        $gone = $this->event($w->site, 'Old Gig');
        $gone->update(['ends_at' => now()->subDay(), 'starts_at' => now()->subDays(2)]);
        $r = $this->get('/s/savanna/events')->assertOk();
        $r->assertSee('Jazz Night')->assertSee('Live music under the stars')->assertSee('From KES 500.00')->assertSee('Get tickets');
        $r->assertDontSee('Private Wedding')->assertDontSee('Old Gig');
        $this->get('/s/savanna')->assertSee('Upcoming events')->assertSee('Jazz Night');
    }

    public function test_sold_out_events_offer_no_ticket_button(): void
    {
        $w = $this->web();
        $e = $this->event($w->site, 'Tiny Show', true, 1);
        $t = TicketType::where('event_id', $e->id)->first();
        $t->update(['capacity' => 0]);
        $this->get('/s/savanna/events')->assertSee('Tiny Show')->assertSee('Sold out')->assertDontSee('Get tickets');
    }

    public function test_events_work_on_their_own_without_a_website(): void
    {
        [$site] = $this->site('SOLO');
        $this->event($site, 'Comedy Night');
        $this->get('/events/solo')->assertOk()->assertSee('Comedy Night')->assertSee(route('tk.form', ['SOLO', Event::where('name', 'Comedy Night')->value('id')]), false);
        $this->get('/events/nowhere')->assertNotFound();
        [$empty] = $this->site('NONE');
        $this->get('/events/none')->assertOk()->assertSee('No events are on sale');
    }

    public function test_a_listing_cover_is_served_only_for_a_public_event(): void
    {
        $w = $this->web();
        $e = $this->event($w->site, 'Art Night');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        app(TicketingService::class)->setCover($this->user('manager'), $e, $png);
        $sha = \App\Models\BrandImage::where('owner_type', 'event')->where('owner_id', $e->id)->value('sha1');
        $this->get("/events/WEB/{$e->id}/cover/$sha")->assertOk();
        $this->get('/events/WEB/'.$e->id.'/cover/'.str_repeat('a', 40))->assertNotFound();
        $e->update(['is_public' => false]);
        $this->get("/events/WEB/{$e->id}/cover/$sha")->assertNotFound();
    }

    public function test_listing_needs_the_online_ticket_page(): void
    {
        [$site] = $this->site('LST');
        $e = $this->event($site, 'Quiet Night', false);
        $e->update(['online_sales' => false]);
        $this->expectException(\App\Support\ApiError::class);
        app(TicketingService::class)->setListing($this->user('manager'), $e->refresh(), true, null);
    }

    public function test_the_editor_saves_the_template_pages_and_switches(): void
    {
        $w = $this->web([], []);
        $u = $this->user('owner');
        $this->actingAs($u)->get(route('online.edit', [$w, 'tab' => 'site']))->assertOk()->assertSee('Lenox')->assertSee('Street');
        $this->actingAs($u)->post(route('online.update', $w), ['tab' => 'site', 'template' => 'street', 'features' => ['site' => 1, 'menu' => 1], 'site_pages' => ['colors' => 'brand', 'hero_title' => 'Burgers!', 'hero_cta' => 'menu',
            'highlights' => [['title' => 'Fast', 'text' => 'Ready in 10']], 'email' => 'hello@savanna.test']])->assertRedirect();
        $w->refresh();
        $this->assertSame('street', $w->template);
        $this->assertTrue($w->features['site']);
        $this->assertFalse($w->features['events']);
        $this->assertSame('brand', $w->site_pages['colors']);
        $this->assertSame('hello@savanna.test', $w->site_pages['email']);
        $this->assertSame('savanna', $w->slug, 'the other settings stay as they were');
        $this->get('/s/savanna')->assertOk()->assertSee('Burgers!')->assertSee('Fast');
    }

    public function test_an_event_manager_lists_an_event_from_the_ticket_page(): void
    {
        [$site] = $this->site('TKT');
        $e = $this->event($site, 'Open Mic', false);
        $u = $this->user('manager');
        $this->actingAs($u)->get(route('bq.tickets', $e))->assertOk()->assertSee('Public events page');
        $this->actingAs($u)->post(route('bq.tickets.listing', $e), ['is_public' => 1, 'public_summary' => 'Bring a song'])->assertRedirect();
        $this->assertTrue($e->refresh()->is_public);
        $this->get('/events/tkt')->assertSee('Open Mic')->assertSee('Bring a song');
        $this->actingAs($u)->post(route('bq.tickets.listing', $e), ['public_summary' => ''])->assertRedirect();
        $this->assertFalse($e->refresh()->is_public);
    }

    public function test_the_picture_store_accepts_an_event_cover_only(): void
    {
        $this->expectException(\App\Support\ApiError::class);
        [$site] = $this->site('PIC');
        $e = $this->event($site, 'Pic Night', false);
        app(GuestBrandService::class)->store($this->user('manager'), 'event', $e->id, $site->id, 'logo', 'x');
    }

    public function test_the_page_builder_saves_pages_blocks_and_home_order(): void
    {
        $w = $this->web();
        $u = $this->user('owner');
        $post = ['tab' => 'pages', 'site_pages' => [
            'home' => ['highlights' => ['show' => 1, 'pos' => 50], 'about' => ['show' => 1, 'pos' => 40], 'offers' => ['pos' => 70], 'gallery' => ['show' => 1, 'pos' => 60], 'events' => ['show' => 1, 'pos' => 10]],
            'custom' => [['title' => 'Private Catering', 'slug' => '', 'nav' => 1, 'blocks' => [
                ['type' => 'text', 'heading' => 'We cater anywhere', 'body' => 'Weddings and offices.', 'sort' => 20],
                ['type' => 'quote', 'heading' => 'Wanjiru', 'body' => 'Best nyama choma in town', 'sort' => 10],
                ['type' => 'button', 'label' => 'Visit us', 'target' => 'url', 'url' => 'https://example.com/book', 'sort' => 30],
                ['type' => 'button', 'label' => 'Unsafe', 'target' => 'url', 'url' => 'javascript:alert(1)', 'sort' => 40],
                ['type' => 'button', 'label' => 'Plain http', 'target' => 'url', 'url' => 'http://example.com', 'sort' => 50],
                ['type' => 'image_text', 'heading' => 'Our kitchen', 'body' => 'Fire and smoke', 'image' => str_repeat('b', 40), 'sort' => 60],
                ['type' => 'bogus', 'heading' => 'x'], ['type' => ''],
            ]], ['title' => 'Old page', 'delete' => 1]]]];
        $this->actingAs($u)->get(route('online.edit', [$w, 'tab' => 'pages']))->assertOk()->assertSee('Page builder')->assertSee('Home page sections');
        $this->actingAs($u)->post(route('online.update', $w), $post)->assertRedirect();
        $w->refresh();
        $this->assertSame('private-catering', $w->site_pages['custom'][0]['slug']);
        $this->assertCount(1, $w->site_pages['custom'], 'a deleted page is gone');
        $this->assertSame(['quote', 'text', 'button', 'image_text'], array_column($w->site_pages['custom'][0]['blocks'], 'type'), 'blocks follow their position; unsafe or empty ones are dropped');
        $this->assertSame('', $w->site_pages['custom'][0]['blocks'][3]['image'], 'a picture that is not the website\'s own is dropped');
        $this->assertSame('Grilled the Kenyan way', $w->site_pages['hero_title'], 'the other words are untouched');
        $this->assertSame(['events', 'about', 'highlights', 'gallery', 'offers'], $w->site_pages['home_order']);
        $this->assertSame(['offers'], $w->site_pages['home_hidden']);

        $r = $this->get('/s/savanna/p/private-catering')->assertOk();
        $r->assertSee('We cater anywhere')->assertSee('Best nyama choma in town')->assertSee('https://example.com/book', false)->assertDontSee('javascript:alert', false)->assertDontSee('Plain http');
        $this->get('/s/savanna')->assertSee('Private Catering')->assertDontSee('Nyama combo');
        $this->get('/s/savanna/p/nothing')->assertNotFound();

        $this->actingAs($u)->post(route('online.update', $w), ['tab' => 'site', 'template' => 'fresh', 'features' => ['site' => 1], 'site_pages' => ['hero_title' => 'New words']])->assertRedirect();
        $w->refresh();
        $this->assertSame('private-catering', $w->site_pages['custom'][0]['slug'], 'saving the words keeps the pages');
        $this->assertSame(['offers'], $w->site_pages['home_hidden']);
    }

    public function test_a_page_with_the_menu_off_in_the_nav_is_not_listed(): void
    {
        $w = $this->web();
        $w->update(['site_pages' => ['custom' => [['title' => 'Hidden one', 'slug' => 'hidden-one', 'nav' => false, 'blocks' => [['type' => 'text', 'heading' => 'Hi', 'body' => 'There', 'image' => '', 'side' => 'right', 'label' => '', 'target' => 'menu', 'url' => '']]]]]]);
        $this->get('/s/savanna')->assertDontSee('Hidden one');
        $this->get('/s/savanna/p/hidden-one')->assertOk()->assertSee('Hi');
    }

    public function test_the_order_page_shows_the_ordering_page_inside_the_website(): void
    {
        $w = $this->web();
        $this->get('/s/savanna')->assertSee(route('site.order', 'savanna'), false);
        $this->get('/s/savanna/order')->assertOk()->assertSee('<iframe', false)->assertSee('embed=1', false);
        $w->update(['features' => ['site' => true, 'store' => false]]);
        $this->get('/s/savanna/order')->assertNotFound();
        $this->get('/s/savanna')->assertSee(route('web.show', 'savanna'), false);
        $w->update(['features' => ['site' => true], 'mode' => 'qr_menu']);
        $this->get('/s/savanna/order')->assertNotFound();
    }

    public function test_only_the_embedded_ordering_page_may_be_framed_and_only_by_the_same_site(): void
    {
        $this->web();
        $plain = $this->get('/w/savanna')->assertOk();
        $this->assertSame('DENY', $plain->headers->get('X-Frame-Options'));
        $emb = $this->get('/w/savanna?embed=1')->assertOk();
        $this->assertSame('SAMEORIGIN', $emb->headers->get('X-Frame-Options'));
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $emb->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('class="bhero', $emb->getContent(), 'the embedded page has no header of its own');
        $this->assertStringContainsString('class="bhero', $plain->getContent());
    }
}
