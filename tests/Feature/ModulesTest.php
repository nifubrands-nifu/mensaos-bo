<?php

namespace Tests\Feature;

use App\Support\Modules;
use Tests\TestCase;

/** Module arrangement: what each role sees, and that the menu never repeats a link. */
class ModulesTest extends TestCase
{
    private function labels($u): array
    {
        return collect(Modules::tree($u))->pluck('label')->all();
    }

    public function test_each_role_sees_its_own_modules(): void
    {
        $this->assertContains('Purchase Manager', $this->labels($this->user('manager')));
        $this->assertContains('Finances', $this->labels($this->user('accountant')));
        $this->assertGreaterThanOrEqual(4, count($this->labels($this->user('owner'))));
        $this->assertNotContains('Online ordering', $this->labels($this->user('viewer')));   // the viewer may read sales reports, which sit under Finances
        $this->assertNotContains('Purchase Manager', $this->labels($this->user('viewer')));
    }

    public function test_no_module_menu_repeats_a_url(): void
    {
        foreach (Modules::tree($this->user('owner')) as $m) {
            $urls = [];
            foreach ($m['groups'] as $g) {
                foreach ($g['items'] as $it) {
                    if ($it['built'] && ($it['nav'] ?? true)) {
                        $urls[] = $it['url'];
                    }
                }
            }
            $this->assertCount(count(array_unique($urls)), $urls, $m['label'].' repeats a link');
        }
    }

    public function test_map_and_nav_render_and_planned_items_have_no_link(): void
    {
        $this->actingAs($this->user('owner'))->get(route('modules.index'))->assertOk()->assertSee('planned');
        $this->get(route('dashboard'))->assertOk()->assertSee('Stocklist');
        foreach (Modules::tree($this->user('owner'), true) as $m) {
            foreach ($m['groups'] as $g) {
                foreach ($g['items'] as $it) {
                    if (! $it['built']) {
                        $this->assertEmpty($it['url']);
                    }
                }
            }
        }
    }
}
