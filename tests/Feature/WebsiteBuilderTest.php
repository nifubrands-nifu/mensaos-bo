<?php

namespace Tests\Feature;

use App\Models\Website;
use App\Services\SiteTemplates;
use Tests\TestCase;

/** The website builder: templates, blocks on the home page and on the venue's own pages, safe saving, live preview. */
class WebsiteBuilderTest extends TestCase
{
    private function web(array $over = []): Website
    {
        [$site] = $this->site('BLD');

        return Website::create($over + ['name' => 'Savanna Grill', 'slug' => 'savanna', 'mode' => 'delivery', 'site_id' => $site->id, 'is_active' => true, 'payments' => ['cash'], 'template' => 'lenox',
            'features' => ['site' => true], 'site_pages' => ['hero_title' => 'Grilled the Kenyan way', 'offers' => [['tag' => 'Lunch', 'title' => 'Nyama combo', 'text' => 'Meat and sides']]]]);
    }

    public function test_there_are_eight_templates_and_each_has_a_starter_that_renders(): void
    {
        $this->assertCount(8, SiteTemplates::ALL);
        $w = $this->web();
        $u = $this->user('owner');
        foreach (array_keys(SiteTemplates::ALL) as $k) {
            $layout = ['home' => SiteTemplates::starter($k, $w), 'pages' => []];
            $this->assertNotEmpty($layout['home']);
            $clean = SiteTemplates::cleanLayout($layout, []);
            $this->assertSame(array_column($layout['home'], 'type'), array_column($clean['home'], 'type'), $k.' keeps all its blocks');
            $this->assertSame(array_column($layout['home'], 'id'), array_column($clean['home'], 'id'), $k.' ids are valid');
            $this->actingAs($u)->postJson(route('online.builder.preview', $w), ['layout' => $layout, 'template' => $k, 'which' => 'home'])->assertOk()->assertJsonPath('html', fn ($h) => str_contains($h, 'data-t="'.$k.'"'));
        }
    }

    public function test_a_site_that_never_used_the_builder_opens_with_its_words_as_blocks(): void
    {
        $w = $this->web();
        $home = SiteTemplates::homeBlocks($w);
        $this->assertSame('hero', $home[0]['type']);
        $this->assertSame('Grilled the Kenyan way', $home[0]['heading']);
        $this->assertContains('offers', array_column($home, 'type'));
        $this->actingAs($this->user('owner'))->get(route('online.builder', $w))->assertOk()->assertSee('Website builder')->assertSee('Choose a template');
        $this->get('/s/savanna')->assertOk()->assertSee('Grilled the Kenyan way')->assertSee('Nyama combo');
    }

    public function test_saving_the_layout_changes_the_public_site_and_keeps_the_other_words(): void
    {
        $w = $this->web();
        $u = $this->user('owner');
        $layout = ['home' => [
            ['id' => 'aaaa1111', 'type' => 'hero', 'heading' => 'Welcome to the grill', 'sub' => 'Since 1999', 'cta' => 'menu', 'cta2' => 'order', 'style' => 'plain', 'height' => 'short', 'align' => 'center', 'bg' => 'none'],
            ['id' => 'bbbb2222', 'type' => 'faq', 'heading' => 'Good to know', 'items' => [['q' => 'Do you take bookings?', 'a' => 'Yes, any day.']], 'bg' => 'alt'],
            ['id' => 'cccc3333', 'type' => 'cta_banner', 'heading' => 'Hungry?', 'body' => '', 'label' => 'Order now', 'target' => 'order', 'url' => '', 'bg' => 'brand'],
        ], 'pages' => [['title' => 'Catering', 'slug' => 'catering', 'nav' => true, 'blocks' => [['id' => 'dddd4444', 'type' => 'text', 'heading' => 'We cater', 'body' => 'Weddings and offices.', 'align' => 'left', 'bg' => 'none']]]]];
        $this->actingAs($u)->postJson(route('online.builder.save', $w), ['layout' => $layout, 'template' => 'noir'])->assertOk()->assertJsonPath('ok', true);
        $w->refresh();
        $this->assertSame('noir', $w->template);
        $this->assertSame('Grilled the Kenyan way', $w->site_pages['hero_title'], 'the Website pages words are untouched');
        $this->get('/s/savanna')->assertOk()->assertSee('Welcome to the grill')->assertSee('Do you take bookings?')->assertSee('Hungry?')->assertSee('data-t="noir"', false)->assertDontSee('Nyama combo');
        $this->get('/s/savanna/p/catering')->assertOk()->assertSee('We cater');
        $this->get('/s/savanna')->assertSee('Catering');
    }

    public function test_unsafe_or_unknown_input_is_dropped_and_text_is_escaped(): void
    {
        $w = $this->web();
        $layout = ['home' => [
            ['id' => 'a1', 'type' => 'script', 'heading' => 'x'],
            ['type' => 'button', 'label' => 'Bad', 'target' => 'url', 'url' => 'javascript:alert(1)'],
            ['type' => 'button', 'label' => 'Plain', 'target' => 'url', 'url' => 'http://example.com'],
            ['type' => 'button', 'label' => 'Good', 'target' => 'url', 'url' => 'https://example.com/x'],
            ['type' => 'text', 'heading' => '<script>alert(1)</script>', 'body' => 'x', 'image' => 'nope', 'bg' => 'evil'],
            ['type' => 'image_text', 'heading' => 'Kitchen', 'body' => 'x', 'image' => str_repeat('b', 40)],
        ], 'pages' => [['title' => 'A', 'slug' => 'Bad Slug!!', 'blocks' => []], ['title' => 'B', 'slug' => 'Bad Slug', 'blocks' => []], ['title' => '', 'slug' => 'empty']]];
        $clean = SiteTemplates::cleanLayout($layout, []);
        $this->assertSame(['button', 'button', 'button', 'text', 'image_text'], array_column($clean['home'], 'type'));
        $this->assertSame('', $clean['home'][0]['url']);
        $this->assertSame('', $clean['home'][1]['url']);
        $this->assertSame('https://example.com/x', $clean['home'][2]['url']);
        $this->assertSame('none', $clean['home'][3]['bg']);
        $this->assertSame('', $clean['home'][4]['image'], 'a picture that is not the website\'s own is dropped');
        $this->assertSame(['bad-slug', 'bad-slug-2'], array_column($clean['pages'], 'slug'));
        $this->assertCount(2, $clean['pages'], 'a page with no name is dropped');
        $w->update(['site_pages' => $w->site_pages + ['layout' => $clean]]);
        $this->get('/s/savanna')->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('javascript:alert', false);
    }

    public function test_limits_hold_and_a_viewer_can_look_but_not_save(): void
    {
        $w = $this->web();
        $blocks = array_fill(0, 60, ['type' => 'divider', 'style' => 'line']);
        $pages = array_fill(0, 12, ['title' => 'P', 'slug' => 'p', 'blocks' => []]);
        $clean = SiteTemplates::cleanLayout(['home' => $blocks, 'pages' => $pages], []);
        $this->assertCount(SiteTemplates::MAX_BLOCKS, $clean['home']);
        $this->assertCount(SiteTemplates::MAX_PAGES, $clean['pages']);
        $this->assertCount(SiteTemplates::MAX_BLOCKS, array_unique(array_column($clean['home'], 'id')), 'every block has its own id');
        $viewer = $this->user('accountant');
        if (! $viewer->allows('config.edit')) {
            $this->actingAs($viewer)->postJson(route('online.builder.save', $w), ['layout' => ['home' => [], 'pages' => []], 'template' => 'noir'])->assertForbidden();
        }
        $this->actingAs($this->user('owner'))->postJson(route('online.builder.save', $w), ['layout' => 'not json', 'template' => 'noir'])->assertStatus(422);
        $this->assertSame('lenox', $w->refresh()->template);
    }

    public function test_the_preview_shows_the_draft_without_saving_it(): void
    {
        $w = $this->web();
        $layout = ['home' => [['id' => 'eeee5555', 'type' => 'text', 'heading' => 'Only in the draft', 'body' => 'Hello', 'align' => 'left', 'bg' => 'none']], 'pages' => []];
        $r = $this->actingAs($this->user('owner'))->postJson(route('online.builder.preview', $w), ['layout' => $layout, 'template' => 'sunrise', 'which' => 'home'])->assertOk();
        $this->assertStringContainsString('Only in the draft', $r->json('html'));
        $this->assertStringContainsString('data-bid="eeee5555"', $r->json('html'));
        $this->assertSame('lenox', $w->refresh()->template);
        $this->get('/s/savanna')->assertDontSee('Only in the draft');
        $this->postJson(route('online.builder.preview', $w), ['layout' => $layout])->assertUnauthorized();
    }

    public function test_the_old_page_editor_tab_points_to_the_builder_and_old_pages_still_show(): void
    {
        $w = $this->web(['site_pages' => ['custom' => [['title' => 'Old page', 'slug' => 'old', 'nav' => 1, 'blocks' => [['type' => 'text', 'heading' => 'Older words', 'body' => 'Kept.']]]]]]);
        $this->actingAs($this->user('owner'))->get(route('online.edit', [$w, 'tab' => 'pages']))->assertOk()->assertSee(route('online.builder', $w), false);
        $this->get('/s/savanna/p/old')->assertOk()->assertSee('Older words');
        $page = SiteTemplates::customPages($w);
        $this->assertSame('text', $page[0]['blocks'][0]['type']);
        $this->assertNotSame('', $page[0]['blocks'][0]['id']);
    }
}
