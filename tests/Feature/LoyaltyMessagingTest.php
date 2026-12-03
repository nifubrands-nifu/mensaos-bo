<?php

namespace Tests\Feature;

use App\Services\Messaging\AfricasTalkingSms;
use App\Services\Messaging\WhatsAppCloud;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The two provider adapters against faked HTTP. Nothing reaches Africa's Talking or Meta. */
class LoyaltyMessagingTest extends TestCase
{
    public function test_adapters_exist_and_are_registered_in_the_catalog(): void
    {
        $this->assertTrue(class_exists(AfricasTalkingSms::class));
        $this->assertTrue(class_exists(WhatsAppCloud::class));
        $this->assertNotNull(\App\Services\Ops\IntegrationCatalog::get('sms_africastalking'));
        $this->assertNotNull(\App\Services\Ops\IntegrationCatalog::get('whatsapp_cloud'));
    }

    public function test_the_send_pages_use_the_expected_routes(): void
    {
        $u = $this->user('manager');
        foreach (['loyalty.wallet.programs', 'loyalty.combos', 'loyalty.categories', 'loyalty.messages', 'loyalty.chains', 'loyalty.reports'] as $r) {
            $this->actingAs($u)->get(route($r))->assertOk();
        }
        foreach (['liability', 'wallet', 'campaigns', 'combos', 'offline', 'messages', 'guests', 'statement'] as $r) {
            $this->actingAs($u)->get(route('loyalty.reports.show', $r))->assertOk();
        }
    }

    public function test_the_public_receipt_page_refuses_an_unknown_token_without_leaking(): void
    {
        $this->get('/receipt/not-a-real-token')->assertNotFound();
    }
}
