<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Models\Customer;
use App\Models\FeedbackForm;
use App\Models\FeedbackResponse;
use App\Models\OnlineSoldout;
use App\Models\Website;
use App\Services\CustomerService;
use App\Services\FeedbackService;
use App\Services\OnlineMenuService;
use App\Services\OnlineOrderService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Sold-out items on the online menu, upsell pairings, and the guest feedback system. */
class SoldOutAndFeedbackTest extends TestCase
{
    private function shop(): array
    {
        [$site, $token] = $this->site();
        $mk = fn (string $entity, string $code, array $data, string $name = '') => ConfigEntry::create(['entity' => $entity, 'code' => $code, 'name' => $name ?: $code, 'data' => $data, 'is_active' => true, 'revision' => 1]);
        $mk('item', 'BURGER', ['goes_with' => ['COLA'], 'pitch' => 'Chef favourite'], 'Burger');
        $mk('item', 'COLA', ['course' => 'Beverages'], 'Cola');
        $mk('price_list', 'STD', ['is_default' => true], 'Standard');
        $mk('list_price', 'STD-BURGER', ['price_list' => 'STD', 'sku' => 'BURGER', 'price' => 10]);
        $mk('list_price', 'STD-COLA', ['price_list' => 'STD', 'sku' => 'COLA', 'price' => 3]);
        $w = Website::create(['name' => 'Cafe', 'slug' => 'cafe', 'mode' => 'dine_in', 'site_id' => $site->id, 'is_active' => true, 'payments' => ['cash'], 'user_fields' => []]);

        return [$w, $site, $token];
    }

    private function items(Website $w): array
    {
        return collect(app(OnlineMenuService::class)->menu($w)['categories'])->flatMap(fn ($c) => $c['items'])->keyBy('sku')->all();
    }

    private function order(Website $w, string $sku): array
    {
        return ['lines' => [['sku' => $sku, 'size' => '', 'qty' => 1]], 'general' => true, 'table' => '4', 'customer' => ['name' => 'Bo'], 'payment_method' => 'cash'];
    }

    public function test_a_sold_out_item_is_still_listed_but_cannot_be_ordered(): void
    {
        [$w, $site] = $this->shop();
        $svc = app(OnlineOrderService::class);
        $this->assertFalse($this->items($w)['burger']['sold_out']);
        $svc->quote($w, $this->order($w, 'burger'));

        OnlineSoldout::create(['site_id' => $site->id, 'sku' => 'burger', 'source' => 'bo']);
        $this->assertTrue($this->items($w)['burger']['sold_out'], 'still on the menu, marked sold out');
        $this->assertFalse($this->items($w)['cola']['sold_out']);
        try {
            $svc->quote($w, $this->order($w, 'burger'));
            $this->fail('a sold out item must not be orderable');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('sold out', $e->errors()['lines'][0]);
        }
        $svc->quote($w, $this->order($w, 'cola'));   // the rest of the menu is unaffected
    }

    public function test_the_tills_out_of_stock_list_replaces_its_own_rows_only(): void
    {
        [$w, $site, $token] = $this->shop();
        OnlineSoldout::create(['site_id' => $site->id, 'sku' => 'cola', 'source' => 'bo']);
        $this->withToken($token)->postJson('/api/v1/sync/online-orders/stock', ['skus' => ['BURGER']])->assertOk()->assertJsonPath('sold_out', 1);
        $this->assertTrue($this->items($w)['burger']['sold_out']);
        $this->withToken($token)->postJson('/api/v1/sync/online-orders/stock', ['skus' => []])->assertOk();
        $this->assertFalse($this->items($w)['burger']['sold_out'], 'the till cleared it, so it comes back');
        $this->assertTrue($this->items($w)['cola']['sold_out'], 'a Back Office switch-off is not undone by the till');
        $this->get('/w/cafe/stock')->assertOk()->assertJsonPath('sold_out.0', 'cola');
    }

    public function test_back_office_can_switch_an_item_off_and_on(): void
    {
        [$w, $site] = $this->shop();
        $u = $this->user('owner');
        $this->actingAs($u)->post(route('online.stock.toggle'), ['website' => $w->id, 'sku' => 'COLA', 'note' => 'No ice'])->assertRedirect();
        $this->assertTrue($this->items($w)['cola']['sold_out']);
        $this->actingAs($u)->get(route('online.stock', ['w' => $w->id]))->assertOk()->assertSee('No ice');
        $this->actingAs($u)->post(route('online.stock.toggle'), ['website' => $w->id, 'sku' => 'cola', 'back' => 1])->assertRedirect();
        $this->assertFalse($this->items($w)['cola']['sold_out']);
    }

    public function test_pairings_and_selling_lines_reach_the_page(): void
    {
        [$w] = $this->shop();
        $b = $this->items($w)['burger'];
        $this->assertSame(['cola'], $b['goes_with']);
        $this->assertSame('Chef favourite', $b['pitch']);
        $this->get('/w/cafe')->assertOk()->assertSee('Make it complete', false)->assertSee('Clear basket', false)->assertSee('Remove', false);
    }

    public function test_the_page_always_shows_the_payment_choice_that_is_ready(): void
    {
        [$w] = $this->shop();
        $w->update(['payments' => ['mpesa', 'cash']]);   // M-Pesa is not set up in the test, so only cash is offered, and it is ticked
        $this->get('/w/cafe')->assertOk()->assertSee('name="pay" value="cash" checked', false)->assertDontSee('value="mpesa"', false);
        $w->update(['payments' => ['mpesa']]);
        $this->get('/w/cafe')->assertOk()->assertSee('No payment method is available', false);
    }

    // ------------------------------------------------------------------ feedback

    private function form(array $over = []): FeedbackForm
    {
        return app(FeedbackService::class)->saveForm(null, $over + ['name' => 'Main room', 'aspects' => "Food\nService\nAmbience", 'is_active' => true, 'ask_comment' => true, 'ask_contact' => true, 'ask_recommend' => true]);
    }

    public function test_a_guest_rates_the_visit_and_the_things_that_matter(): void
    {
        $f = $this->form();
        $this->assertSame(['food', 'service', 'ambience'], array_column($f->aspects, 'key'));
        $this->get('/f/'.$f->slug)->assertOk()->assertSee('Overall, how was it?')->assertSee('Service');
        $this->postJson('/f/'.$f->slug, ['overall' => 4, 'ratings' => ['food' => 5, 'service' => 2, 'bogus' => 5], 'recommend' => 9, 'comment' => 'Slow but tasty', 'src' => 'qr'])->assertOk()->assertJsonPath('ok', true);
        $r = FeedbackResponse::first();
        $this->assertSame(4, $r->overall);
        $this->assertSame(['food' => 5, 'service' => 2], $r->ratings, 'unknown aspects are dropped and skipped ones stay empty');
        $this->assertSame('qr', $r->source);
    }

    public function test_a_rating_is_required_and_a_double_tap_is_not_counted_twice(): void
    {
        $f = $this->form();
        $this->postJson('/f/'.$f->slug, ['overall' => 0])->assertStatus(422);
        $this->postJson('/f/'.$f->slug, ['overall' => 5])->assertOk();
        $this->postJson('/f/'.$f->slug, ['overall' => 5])->assertStatus(422);
        $this->assertSame(1, FeedbackResponse::count());
        $this->postJson('/f/'.$f->slug, ['overall' => 1, 'website' => 'spam'])->assertOk();   // the honeypot answers politely and stores nothing
        $this->assertSame(1, FeedbackResponse::count());
    }

    public function test_an_answer_is_linked_to_the_customer_it_belongs_to(): void
    {
        $by = $this->user('owner');
        $c = app(CustomerService::class)->save($by, null, ['display_name' => 'Ann Guest']);
        app(CustomerService::class)->addContact($by, $c, ['kind' => 'email', 'value' => 'Ann@Example.com']);
        app(CustomerService::class)->addContact($by, $c, ['kind' => 'phone', 'value' => '0712 345 678']);
        $f = $this->form();
        $svc = app(FeedbackService::class);
        $a = $svc->submit($f, ['overall' => 5, 'email' => 'ann@example.com'], '1.1.1.1');
        $b = $svc->submit($f, ['overall' => 3, 'phone' => '+254712345678'], '2.2.2.2');
        $x = $svc->submit($f, ['overall' => 3, 'email' => 'stranger@example.com', 'may_contact' => true], '3.3.3.3');
        $this->assertSame($c->id, $a->customer_id);
        $this->assertSame($c->id, $b->customer_id);
        $this->assertNull($x->customer_id);
        $this->assertTrue($x->may_contact);
        $this->expectException(ApiError::class);
        $svc->submit($f, ['overall' => 3, 'email' => 'not-an-email'], '4.4.4.4');
    }

    public function test_the_numbers_and_the_inbox(): void
    {
        $f = $this->form();
        $svc = app(FeedbackService::class);
        $svc->submit($f, ['overall' => 5, 'ratings' => ['food' => 5], 'recommend' => 10], '1.1.1.1');
        $svc->submit($f, ['overall' => 1, 'ratings' => ['food' => 1], 'recommend' => 2, 'comment' => 'Cold soup'], '2.2.2.2');
        $s = $svc->stats(null, null, now()->subDay(), now());
        $this->assertSame(2, $s['n']);
        $this->assertEquals(3.0, $s['avg']);
        $this->assertSame(0, $s['nps'], 'one promoter, one detractor');
        $this->assertEquals(3.0, $s['aspects']['Food']['avg']);
        $this->assertSame(1, $s['low']);
        $u = $this->user('owner');
        $this->actingAs($u)->get(route('fb.index'))->assertOk()->assertSee('Cold soup')->assertSee('Follow up');
        $row = FeedbackResponse::where('overall', 1)->first();
        $this->actingAs($u)->post(route('fb.handle', $row), ['status' => 'resolved', 'reply' => 'Called and refunded'])->assertRedirect();
        $this->assertSame('resolved', $row->refresh()->status);
        $this->assertSame(0, $svc->stats(null, null, now()->subDay(), now())['low']);
        $this->actingAs($u)->get(route('fb.export'))->assertOk()->assertSee('Cold soup');
    }

    public function test_the_admin_can_make_a_form_and_get_its_qr_and_embed_codes(): void
    {
        $u = $this->user('owner');
        $this->actingAs($u)->post(route('fb.form.store'), ['name' => 'Rooftop', 'aspects' => "Food\nView", 'is_active' => 1, 'review_url' => 'https://g.page/r/abc'])->assertRedirect();
        $f = FeedbackForm::where('name', 'Rooftop')->firstOrFail();
        $this->assertSame('rooftop', $f->slug);
        $this->actingAs($u)->get(route('fb.share', $f))->assertOk()->assertSee('/f/rooftop/embed.js', false)->assertSee('src=qr', false);
        $this->get('/f/rooftop/embed.js')->assertOk()->assertHeader('Content-Type', 'application/javascript; charset=utf-8')->assertSee('/f/rooftop/embed', false);
        $r = $this->get('/f/rooftop/embed')->assertOk();
        $this->assertStringNotContainsString('DENY', (string) $r->headers->get('X-Frame-Options'), 'the embed page may be framed');
        $this->get('/f/rooftop')->assertOk()->assertHeader('X-Frame-Options', 'DENY');
        $this->postJson('/f/rooftop', ['overall' => 5])->assertOk()->assertJsonPath('review', 'https://g.page/r/abc');
        $f->update(['is_active' => false]);
        $this->get('/f/rooftop')->assertNotFound();
    }

    public function test_feedback_screens_need_a_signed_in_user(): void
    {
        $this->get(route('fb.index'))->assertRedirect();
        $this->get(route('online.stock'))->assertRedirect();
    }
}
