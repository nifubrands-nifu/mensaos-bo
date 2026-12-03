<?php

namespace Tests\Feature;

use App\Models\DocumentTemplate;
use App\Models\PurchaseOrder;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Services\Documents\DocumentBuilders;
use App\Services\Documents\DocumentRegistry;
use App\Services\Documents\DocumentRenderer;
use App\Services\Documents\DocumentSamples;
use App\Services\Documents\DocumentService;
use App\Services\Documents\TemplateConfig;
use App\Support\ApiError;
use Tests\TestCase;

/** Document templates: every printable document renders from its template, templates are safe and permissioned, and the print pages use them. */
class DocumentTemplatesTest extends TestCase
{
    private function po(string $siteCode = 'MAIN'): PurchaseOrder
    {
        [$site] = $this->site($siteCode);
        $sup = Supplier::create(['name' => 'Fresh Farms Ltd', 'is_active' => true, 'payment_terms_days' => 14]);
        $item = StockItem::create(['code' => 'TOM1', 'name' => 'Tomatoes', 'unit' => 'kg', 'is_active' => true]);
        $po = PurchaseOrder::create(['number' => 'PO-'.random_int(100, 99999), 'site_id' => $site->id, 'supplier_id' => $sup->id, 'status' => 'approved', 'notes' => 'Deliver before 8am']);
        \App\Models\PurchaseOrderLine::create(['purchase_order_id' => $po->id, 'stock_item_id' => $item->id, 'qty' => 10, 'received_qty' => 0, 'unit_cost_cents' => 12050]);

        return $po;
    }

    public function test_every_document_type_renders_with_sample_data_and_its_own_title(): void
    {
        $u = $this->user('owner');
        $this->assertGreaterThanOrEqual(20, count(DocumentRegistry::all()));
        foreach (DocumentRegistry::all() as $type => $def) {
            $html = DocumentRenderer::html($type, DocumentSamples::make($type), TemplateConfig::merged($type, null), $u, ['toolbar' => true]);
            $this->assertStringContainsString($def['title'], $html, $type);
            $this->assertStringContainsString('SAMPLE-0001', $html, $type);
        }
    }

    public function test_a_template_hides_and_renames_columns_and_fields_and_adds_text(): void
    {
        $u = $this->user('owner');
        $cfg = TemplateConfig::clean('lpo', ['columns' => ['lines' => ['code' => ['show' => '', 'label' => ''], 'item' => ['show' => '1', 'label' => 'Description of goods'], 'qty' => ['show' => '1', 'label' => '']]],
            'fields' => ['supplier' => ['show' => '1', 'label' => 'Vendor'], 'deliver_to' => ['show' => '', 'label' => '']], 'footer' => ['terms' => 'Pay in 14 days to {company}', 'page_numbers' => '1'], 'signatures' => ['show' => '1', 'labels' => "Buyer\nStorekeeper"],
            'watermark' => ['text' => 'COPY'], 'body' => ['row_numbers' => '1']]);
        $html = DocumentRenderer::html('lpo', DocumentSamples::make('lpo'), TemplateConfig::merged('lpo', $cfg), $u);
        $this->assertStringContainsString('Description of goods', $html);
        $this->assertStringNotContainsString('>Code<', $html);
        $this->assertStringContainsString('Vendor', $html);
        $this->assertStringNotContainsString('Deliver to', $html);
        $this->assertStringContainsString('Pay in 14 days to', $html);
        $this->assertStringContainsString('Storekeeper', $html);
        $this->assertStringContainsString('COPY', $html);
    }

    public function test_settings_are_cleaned_and_text_is_escaped(): void
    {
        $u = $this->user('owner');
        $cfg = TemplateConfig::clean('lpo', ['accent' => 'red;}</style><script>x</script>', 'font' => 'Comic', 'font_size' => 400, 'margin_mm' => -3, 'paper' => 'tabloid', 'header' => ['title_text' => '<script>alert(1)</script>'],
            'footer' => ['text' => '<img src=x onerror=alert(1)>']]);
        $this->assertSame('#072d59', strtolower($cfg['accent']));
        $this->assertSame('sans', $cfg['font']);
        $this->assertSame(16, $cfg['font_size']);
        $this->assertSame(4, $cfg['margin_mm']);
        $this->assertSame('a4', $cfg['paper']);
        $html = DocumentRenderer::html('lpo', DocumentSamples::make('lpo'), TemplateConfig::merged('lpo', $cfg), $u);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
    }

    public function test_default_resolution_prefers_the_site_template_then_the_company_one(): void
    {
        $u = $this->user('owner');
        [$site] = $this->site('BR1');
        $svc = app(DocumentService::class);
        $this->assertNull($svc->resolve('grn')[0]);   // nothing saved: the built-in layout
        $svc->ensureDefault($u, 'grn');
        $all = $svc->resolve('grn')[0];
        $this->assertSame('Standard', $all->name);
        $branch = $svc->create($u, 'grn', 'Branch layout', $site->id);
        $svc->makeDefault($u, $branch);
        $this->assertSame($branch->id, $svc->resolve('grn', $site->id)[0]->id);
        $this->assertSame($all->id, $svc->resolve('grn')[0]->id);
        $this->assertSame($all->id, $svc->resolve('grn', 9999)[0]->id);
    }

    public function test_saving_bumps_the_version_and_needs_the_permission(): void
    {
        $u = $this->user('owner');
        $svc = app(DocumentService::class);
        $svc->ensureDefault($u, 'lpo');
        $t = DocumentTemplate::where('doc_type', 'lpo')->first();
        $svc->save($u, $t, 'Standard', null, true, ['accent' => '#112233']);
        $this->assertSame(2, $t->fresh()->version);
        $this->assertSame('#112233', $t->fresh()->config['accent']);
        try {
            $svc->save($this->user('viewer'), $t, 'Hacked', null, true, []);
            $this->fail('A viewer must not change templates.');
        } catch (ApiError $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
        }
        $this->assertSame('Standard', $t->fresh()->name);
        $this->assertDatabaseHas('audit_log', ['action' => 'document_template.updated']);
    }

    public function test_the_default_template_cannot_be_deleted_while_others_exist(): void
    {
        $u = $this->user('owner');
        $svc = app(DocumentService::class);
        $svc->ensureDefault($u, 'lpo');
        $svc->create($u, 'lpo', 'Second');
        $def = DocumentTemplate::where('doc_type', 'lpo')->where('is_default', true)->first();
        $this->expectException(ApiError::class);
        $svc->delete($u, $def);
    }

    public function test_an_lpo_prints_from_the_real_record_with_the_default_layout(): void
    {
        $po = $this->po();
        $html = DocumentRenderer::html('lpo', DocumentBuilders::build('lpo', $po->id), TemplateConfig::merged('lpo', null), $this->user('owner'));
        $this->assertStringContainsString($po->number, $html);
        $this->assertStringContainsString('Fresh Farms Ltd', $html);
        $this->assertStringContainsString('Tomatoes', $html);
        $this->assertStringContainsString('1,205.00', $html);   // 10 x 120.50 in the unit-cost and amount columns' total
        $this->assertStringContainsString('Deliver before 8am', $html);
        $this->assertStringContainsString('Kenya Shillings', $html);   // total in words
    }

    public function test_print_page_is_permissioned_and_site_scoped(): void
    {
        $po = $this->po('PRN');
        $owner = $this->user('owner');
        $this->actingAs($owner)->get(route('documents.print', ['type' => 'lpo', 'id' => $po->id]))->assertOk()->assertSee($po->number);
        $this->actingAs($this->user('hr'))->get(route('documents.print', ['type' => 'lpo', 'id' => $po->id]))->assertForbidden();   // no purchasing.view
        $other = $this->user('storekeeper', ['all_sites' => false]);
        $this->actingAs($other)->get(route('documents.print', ['type' => 'lpo', 'id' => $po->id]))->assertForbidden();   // not assigned to that site
        $this->actingAs($owner)->get('/documents/nonsense/1')->assertNotFound();
    }

    public function test_designer_screens_are_for_people_with_the_permission(): void
    {
        $this->actingAs($this->user('viewer'))->get(route('doctpl.index'))->assertForbidden();
        $owner = $this->user('owner');
        $this->actingAs($owner)->get(route('doctpl.index'))->assertOk()->assertSee('Local purchase order')->assertSee('/administration/document-templates/lpo')->assertDontSee('/administration/document-templates/0');
        $this->actingAs($owner)->get(route('doctpl.edit', 'lpo'))->assertOk()->assertSee('Layout name');
        $this->actingAs($owner)->post(route('doctpl.preview', 'lpo'), ['accent' => '#aa0000', 'sample' => '1'])->assertOk()->assertSee('SAMPLE-0001');
        $t = DocumentTemplate::where('doc_type', 'lpo')->first();
        $this->actingAs($owner)->put(route('doctpl.update', $t), ['name' => 'Standard', 'is_active' => '1', 'accent' => '#aa0000'])->assertRedirect();
        $this->assertSame('#aa0000', $t->fresh()->config['accent']);
    }

    public function test_business_details_appear_in_the_header(): void
    {
        $u = $this->user('owner');
        app(DocumentService::class)->saveBusiness($u, ['company_name' => 'Mensa Grill Ltd', 'company_address' => "Moi Avenue\nNairobi", 'company_pin' => 'P051234567X']);
        $html = DocumentRenderer::html('grn', DocumentSamples::make('grn'), TemplateConfig::merged('grn', null), $u);
        $this->assertStringContainsString('Mensa Grill Ltd', $html);
        $this->assertStringContainsString('Moi Avenue', $html);
        $this->assertStringContainsString('PIN P051234567X', $html);
    }

    public function test_the_company_name_sits_below_the_logo_unless_set_beside(): void
    {
        $u = $this->user('owner');
        app(DocumentService::class)->saveBusiness($u, ['company_name' => 'Mensa Grill Ltd']);
        $below = DocumentRenderer::html('grn', DocumentSamples::make('grn'), TemplateConfig::merged('grn', null), $u);
        $this->assertStringContainsString('class="biz below', $below);
        $cfg = TemplateConfig::clean('grn', ['header' => ['name_position' => 'beside', 'show_name' => '1', 'show_logo' => '1']]);
        $this->assertSame('beside', $cfg['header']['name_position']);
        $this->assertSame('below', TemplateConfig::clean('grn', [])['header']['name_position']);
    }
}
