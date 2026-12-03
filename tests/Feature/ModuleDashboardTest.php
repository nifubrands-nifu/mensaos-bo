<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Every module has its own dashboard with figures, charts and its reports, also on a brand new database. */
class ModuleDashboardTest extends TestCase
{
    public function test_every_module_dashboard_opens_on_an_empty_database(): void
    {
        $m = $this->user('owner');
        $this->site('AAA');
        foreach (['sales' => 'Sales dashboard', 'purchase' => 'Purchase Manager dashboard', 'finance' => 'Finance dashboard', 'hr' => 'HR dashboard', 'crm' => 'CRM dashboard'] as $key => $title) {
            $this->actingAs($m)->get(route('mdash.show', $key))->assertOk()->assertSee($title)->assertSee('bo-chart', false);
        }
    }

    public function test_the_sidebar_leads_every_module_with_its_dashboard(): void
    {
        $m = $this->user('owner');
        $html = $this->actingAs($m)->get('/')->assertOk()->getContent();
        foreach (['sales', 'purchase', 'finance', 'hr', 'crm'] as $key) {
            $this->assertStringContainsString(route('mdash.show', $key), $html);
        }
        $this->assertStringContainsString(route('inventory.dashboard'), $html);
        $this->assertStringContainsString(route('bq.analytics'), $html);
    }

    public function test_an_unknown_module_is_not_found_and_a_user_without_the_right_is_refused(): void
    {
        $this->actingAs($this->user('owner'))->get('/dashboards/nope')->assertNotFound();
        $this->actingAs($this->user('viewer'))->get(route('mdash.show', 'finance'))->assertStatus(403);
    }
}
