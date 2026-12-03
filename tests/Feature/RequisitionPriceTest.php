<?php

namespace Tests\Feature;

use App\Models\Requisition;
use App\Models\Setting;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Models\SupplierPriceList;
use App\Models\User;
use App\Services\PurchasingService;
use App\Services\RequisitionService;
use App\Services\SupplierPriceService;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 16a: supplier price lists and requisitions between sites. */
class RequisitionPriceTest extends TestCase
{
    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        } catch (ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }

    private function item(string $code, string $unit = 'kg'): StockItem
    {
        return app(PurchasingService::class)->saveStockItem($this->user('manager'), null, ['code' => $code, 'name' => ucfirst(strtolower($code)), 'unit' => $unit]);
    }

    private function supplier(string $name = 'Fresh Foods', string $control = 'off'): Supplier
    {
        return app(PurchasingService::class)->saveSupplier($this->user('manager'), null, ['name' => $name, 'payment_terms_days' => 30, 'price_control' => $control]);
    }

    private function day(int $plus = 0): string
    {
        return now()->addDays($plus)->toDateString();
    }

    private function draftList(Supplier $s, array $items, ?string $from = null, string $name = 'Spring prices', ?User $by = null): SupplierPriceList
    {
        $lines = [];
        foreach ($items as $i => $price) {
            $lines[] = ['stock_item_id' => $i, 'price' => $price];
        }

        return app(SupplierPriceService::class)->save($by ?? $this->user('manager'), null, $s->id, $name, $from ?? $this->day(), null, $lines);
    }

    private function approved(Supplier $s, array $items, ?string $from = null, string $name = 'Prices'): SupplierPriceList
    {
        $svc = app(SupplierPriceService::class);
        $l = $this->draftList($s, $items, $from, $name);
        $svc->act($this->user('manager'), $l, 'submit');

        return $svc->act($this->user('manager'), $l, 'approve');
    }

    // ------------------------------------------------------------ price lists

    public function test_a_list_is_validated_and_only_purchasing_staff_may_draft_it(): void
    {
        $s = $this->supplier();
        $flour = $this->item('FLOUR');
        $svc = app(SupplierPriceService::class);
        $m = $this->user('manager');
        $ok = fn (array $over = []) => $svc->save($m, null, $over['supplier'] ?? $s->id, $over['name'] ?? 'List', $over['from'] ?? $this->day(), null, $over['lines'] ?? [['stock_item_id' => $flour->id, 'price' => '12.50']]);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->save($this->user('accountant'), null, $s->id, 'List', $this->day(), null, [['stock_item_id' => $flour->id, 'price' => '1']])));
        $this->assertSame('INVALID', $this->code(fn () => $ok(['supplier' => 999])));
        $this->assertSame('INVALID', $this->code(fn () => $ok(['name' => ' '])));
        $this->assertSame('INVALID', $this->code(fn () => $ok(['from' => $this->day(-1)])));                      // never in the past
        $this->assertSame('INVALID', $this->code(fn () => $ok(['from' => '2026-02-30'])));
        $this->assertSame('INVALID', $this->code(fn () => $ok(['from' => 'soon'])));
        $this->assertSame('INVALID', $this->code(fn () => $ok(['lines' => []])));
        $this->assertSame('INVALID', $this->code(fn () => $ok(['lines' => [['stock_item_id' => $flour->id, 'price' => '0']]])));
        $this->assertSame('INVALID', $this->code(fn () => $ok(['lines' => [['stock_item_id' => $flour->id, 'price' => 'abc']]])));
        $this->assertSame('INVALID', $this->code(fn () => $ok(['lines' => [['stock_item_id' => 999, 'price' => '5']]])));
        $this->assertSame('INVALID', $this->code(fn () => $ok(['lines' => [['stock_item_id' => $flour->id, 'price' => '5'], ['stock_item_id' => $flour->id, 'price' => '6']]])));
        $this->assertSame('INVALID', $this->code(fn () => $ok(['lines' => [['stock_item_id' => $flour->id, 'price' => '5', 'min_qty' => '-1']]])));
        $off = $this->item('OLD');
        $off->update(['is_active' => false]);
        $this->assertSame('INVALID', $this->code(fn () => $ok(['lines' => [['stock_item_id' => $off->id, 'price' => '5']]])));
        $l = $ok();
        $this->assertSame('SPL-00001', $l->number);
        $this->assertSame(1250, $l->lines()->first()->price_cents);
        $this->assertSame('draft', $l->status);
        $inactive = $this->supplier('Gone Ltd');
        $inactive->update(['is_active' => false]);
        $this->assertSame('INVALID', $this->code(fn () => $ok(['supplier' => $inactive->id])));
        $svc->save($m, $l, $s->id, 'Renamed', $this->day(1), 'note', [['stock_item_id' => $flour->id, 'price' => '13']]);                  // a draft can be replaced
        $this->assertSame(1300, $l->refresh()->lines()->first()->price_cents);
        $this->assertSame('Renamed', $l->name);
        $this->assertSame(1, $l->lines()->count());
    }

    public function test_a_list_is_approved_by_someone_else_and_then_cannot_be_edited(): void
    {
        Setting::put('require_second_approver', true);
        $s = $this->supplier();
        $flour = $this->item('FLOUR');
        $svc = app(SupplierPriceService::class);
        $maker = $this->user('manager');
        $checker = $this->user('manager');
        $l = $this->draftList($s, [$flour->id => '10'], null, 'Prices', $maker);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($checker, $l, 'approve')));                         // not submitted
        $svc->act($maker, $l, 'submit');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($maker, $l, 'submit')));
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $svc->act($maker, $l, 'approve')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->act($this->user('accountant'), $l, 'approve')));          // the accountant approves bills, not prices here
        $this->assertSame('INVALID', $this->code(fn () => $svc->act($checker, $l, 'reject', ' ')));
        $svc->act($checker, $l, 'approve');
        $l->refresh();
        $this->assertSame('approved', $l->status);
        $this->assertSame($checker->id, $l->approved_by);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->save($maker, $l, $s->id, 'Edit', $this->day(), null, [['stock_item_id' => $flour->id, 'price' => '1']])));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($checker, $l, 'cancel', 'Oops')));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($checker, $l, 'approve')));
        $this->assertDatabaseHas('audit_log', ['action' => 'pricelist.approve']);
        // a rejected or cancelled list stays that way
        $r = $this->draftList($s, [$flour->id => '11'], null, 'Rejected one', $maker);
        $svc->act($maker, $r, 'submit');
        $svc->act($checker, $r, 'reject', 'Too dear');
        $this->assertSame('Too dear', $r->refresh()->status_reason);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($checker, $r, 'approve')));
        $c = $this->draftList($s, [$flour->id => '11'], null, 'Cancelled one', $maker);
        $svc->act($maker, $c, 'cancel', 'Wrong supplier');
        $this->assertSame('cancelled', $c->refresh()->status);
        // a list whose start date has gone by cannot be approved
        $late = $this->draftList($s, [$flour->id => '11'], $this->day(1), 'Late one', $maker);
        $svc->act($maker, $late, 'submit');
        SupplierPriceList::whereKey($late->id)->update(['effective_from' => $this->day(-1)]);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($checker, $late, 'approve')));
    }

    public function test_the_price_in_force_follows_the_dates_and_each_item(): void
    {
        $s = $this->supplier();
        $other = $this->supplier('Other Co');
        $flour = $this->item('FLOUR');
        $sugar = $this->item('SUGAR');
        $svc = app(SupplierPriceService::class);
        $a = $this->approved($s, [$flour->id => '10', $sugar->id => '20'], $this->day(), 'Base');
        $b = $this->approved($s, [$flour->id => '12'], $this->day(10), 'Flour rise');
        $this->assertSame(1000, $svc->priceOn($s->id, $flour->id)['price_cents']);
        $this->assertSame(1000, $svc->priceOn($s->id, $flour->id, $this->day(9))['price_cents']);
        $this->assertSame(1200, $svc->priceOn($s->id, $flour->id, $this->day(10))['price_cents']);
        $this->assertSame(2000, $svc->priceOn($s->id, $sugar->id, $this->day(30))['price_cents']);                          // only the first list has sugar
        $this->assertNull($svc->priceOn($s->id, $flour->id, $this->day(-1)));                                             // before any list
        $this->assertNull($svc->priceOn($other->id, $flour->id));
        $this->assertSame('SPL-00002', $svc->priceOn($s->id, $flour->id, $this->day(10))['number']);
        // an unapproved list has no say
        $this->draftList($s, [$flour->id => '99'], $this->day(5), 'Draft only');
        $this->assertSame(1000, $svc->priceOn($s->id, $flour->id, $this->day(6))['price_cents']);
        // ending a list
        $m = $this->user('manager');
        $this->assertSame('INVALID', $this->code(fn () => $svc->act($m, $b, 'end', ' ')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->act($m, $b, 'end', 'Contract over', $this->day(5))));       // before it starts
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->act($this->user('viewer'), $b, 'end', 'x')));
        $svc->act($m, $b, 'end', 'Contract over', $this->day(20));
        $this->assertSame(1200, $svc->priceOn($s->id, $flour->id, $this->day(20))['price_cents']);
        $this->assertSame(1000, $svc->priceOn($s->id, $flour->id, $this->day(21))['price_cents']);                           // falls back to the earlier list
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($m, $b, 'end', 'Again', $this->day(25))));             // cannot be extended
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($m, $this->draftList($s, [$flour->id => '1']), 'end', 'x')));  // only approved lists end
        // the same start date: the newer list wins
        $c = $this->approved($s, [$flour->id => '11'], $this->day(30), 'Same day A');
        $d = $this->approved($s, [$flour->id => '13'], $this->day(30), 'Same day B');
        $this->assertSame(1300, $svc->priceOn($s->id, $flour->id, $this->day(30))['price_cents']);
        $numbers = collect($svc->history($flour->id))->pluck('number')->sort()->values()->all();
        $this->assertSame([$a->number, $b->number, $c->number, $d->number], $numbers);                                         // drafts are not history
    }

    public function test_an_approved_price_controls_what_a_purchase_order_may_cost(): void
    {
        $s = $this->supplier('Strict Co', 'block_above');
        $flour = $this->item('FLOUR');
        [$site] = $this->site('AAA');
        $this->approved($s, [$flour->id => '10.00']);
        $po = app(PurchasingService::class);
        $m = $this->user('manager');
        $order = fn (string $cost) => $po->saveOrder($m, null, $site->id, $s->id, [['stock_item_id' => $flour->id, 'qty' => 5, 'unit_cost' => $cost]], null, null);
        $this->assertSame('INVALID', $this->code(fn () => $order('10.50')));                                                  // above the agreed price
        $this->assertSame('OK', $this->code(fn () => $order('10.00')));
        $this->assertSame('OK', $this->code(fn () => $order('9.00')));                                                        // below is allowed by block_above
        $s->update(['price_control' => 'block_any']);
        $this->assertSame('INVALID', $this->code(fn () => $order('9.00')));
        // the price noted on the item still works for a supplier with no list
        $n = $this->supplier('Noted Co', 'block_above');
        \App\Models\SupplierProduct::create(['supplier_id' => $n->id, 'stock_item_id' => $flour->id, 'supplier_name' => 'Flour', 'price_cents' => 800, 'is_active' => true]);
        $this->assertSame('INVALID', $this->code(fn () => $po->saveOrder($m, null, $site->id, $n->id, [['stock_item_id' => $flour->id, 'qty' => 1, 'unit_cost' => '8.50']], null, null)));
        // and an approved list wins over the note
        $this->approved($n, [$flour->id => '9.00']);
        $this->assertSame('OK', $this->code(fn () => $po->saveOrder($m, null, $site->id, $n->id, [['stock_item_id' => $flour->id, 'qty' => 1, 'unit_cost' => '8.90']], null, null)));
    }

    public function test_a_copy_moves_every_price_by_a_percentage(): void
    {
        $s = $this->supplier();
        $flour = $this->item('FLOUR');
        $sugar = $this->item('SUGAR');
        $svc = app(SupplierPriceService::class);
        $a = $this->approved($s, [$flour->id => '10.00', $sugar->id => '3.33']);
        $m = $this->user('manager');
        $c = $svc->copy($m, $a, '5', $this->day(30), 'Next season');
        $this->assertSame('draft', $c->status);
        $this->assertSame(1050, $c->lines()->where('stock_item_id', $flour->id)->value('price_cents'));
        $this->assertSame(350, $c->lines()->where('stock_item_id', $sugar->id)->value('price_cents'));                          // 3.4965 rounds to 3.50
        $this->assertStringContainsString($a->number, $c->note);
        $this->assertSame('INVALID', $this->code(fn () => $svc->copy($m, $a, '500', $this->day(30))));
        $this->assertSame('INVALID', $this->code(fn () => $svc->copy($m, $a, 'lots', $this->day(30))));
        $this->assertSame('INVALID', $this->code(fn () => $svc->copy($m, $a, '5', $this->day(-3))));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->copy($this->user('viewer'), $a, '5', $this->day(30))));
        $z = $svc->copy($m, $a, '', $this->day(31));
        $this->assertSame(1000, $z->lines()->where('stock_item_id', $flour->id)->value('price_cents'));
    }

    public function test_an_import_reports_every_bad_row_and_saves_nothing_unless_all_are_good(): void
    {
        $s = $this->supplier();
        $this->item('FLOUR');
        $this->item('SUGAR');
        $svc = app(SupplierPriceService::class);
        $m = $this->user('manager');
        $bad = "item_code,price,min_qty,supplier_code\nFLOUR,10.5,5,F-1\nNOPE,3,,\nSUGAR,abc,,\nFLOUR,11,,\nSUGAR,2,-1,\n";
        $r = $svc->import($m, $s->id, 'Import', $this->day(), $bad);
        $this->assertNull($r['list']);
        $this->assertSame([3, 4, 5, 6], array_column($r['errors'], 'row'));
        $this->assertStringContainsString('NOPE', $r['errors'][0]['message']);
        $this->assertStringContainsString('twice', $r['errors'][2]['message']);
        $this->assertSame(0, SupplierPriceList::count());
        $good = "\xEF\xBB\xBFitem_code,price,supplier_code\nflour,10.50,F-1\nSUGAR,2,\n\n";
        $r = $svc->import($m, $s->id, 'Import', $this->day(), str_replace("flour", "FLOUR", $good));
        $this->assertSame([], $r['errors']);
        $this->assertSame(2, $r['rows']);
        $this->assertSame('draft', $r['list']->status);
        $this->assertSame('F-1', $r['list']->lines()->where('price_cents', 1050)->value('supplier_code'));
        $this->assertSame('INVALID', $this->code(fn () => $svc->import($m, $s->id, 'Import', $this->day(), "code,cost\nFLOUR,1\n")));     // wrong header
        $this->assertNull($svc->import($m, $s->id, 'Import', $this->day(), "item_code,price\n")['list']);                            // no rows
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->import($this->user('viewer'), $s->id, 'Import', $this->day(), $good)));
        $csv = $svc->csv($r['list']);
        $this->assertStringContainsString("FLOUR,Flour,10.50,0,F-1", $csv);
        $evil = $this->item('EVIL');
        $evil->update(['name' => '=cmd|calc']);
        $l = $this->draftList($s, [$evil->id => '1'], null, 'Evil');
        $this->assertStringContainsString("'=cmd|calc", $svc->csv($l));                                                      // never run as a formula
    }

    public function test_the_comparison_marks_the_cheapest_supplier(): void
    {
        $a = $this->supplier('A Foods');
        $b = $this->supplier('B Foods');
        $flour = $this->item('FLOUR');
        $sugar = $this->item('SUGAR');
        $this->approved($a, [$flour->id => '10', $sugar->id => '5']);
        $this->approved($b, [$flour->id => '9']);
        $r = app(SupplierPriceService::class)->comparison();
        $rows = collect($r['rows'])->keyBy(fn ($x) => $x['item']->code);
        $this->assertSame($b->id, $rows['FLOUR']['cheapest']);
        $this->assertNull($rows['SUGAR']['cheapest']);                                                                       // only one supplier
        $this->assertCount(2, $rows['FLOUR']['prices']);
        $only = app(SupplierPriceService::class)->comparison(null, $a->id);
        $this->assertCount(2, $only['rows']);
        $this->assertCount(0, app(SupplierPriceService::class)->comparison($this->day(-5))['rows']);
        $h = app(SupplierPriceService::class)->history($flour->id);
        $this->assertCount(2, $h);
        $this->assertSame(1000, $h[0]['price_cents']);
    }

    // ------------------------------------------------------------ requisitions

    private function world(): array
    {
        [$ask] = $this->site('SHP');
        [$sup] = $this->site('KIT');
        $flour = $this->item('FLOUR');
        $milk = $this->item('MILK', 'l');
        foreach ([[$flour, 10], [$milk, 4]] as [$i, $q]) {
            StockLedger::create(['site_id' => $sup->id, 'stock_item_id' => $i->id, 'qty' => $q, 'type' => 'receipt']);
        }
        $asker = $this->user('manager', ['all_sites' => false]);
        $asker->sites()->attach($ask->id);
        $giver = $this->user('manager', ['all_sites' => false]);
        $giver->sites()->attach($sup->id);

        return [app(RequisitionService::class), $ask, $sup, $flour, $milk, $asker, $giver];
    }

    private function draft(RequisitionService $svc, User $by, Site $ask, Site $sup, array $lines): Requisition
    {
        return $svc->save($by, null, $ask->id, $sup->id, null, 'For the weekend', $lines);
    }

    public function test_a_requisition_is_validated_and_scoped_to_the_asking_site(): void
    {
        [$svc, $ask, $sup, $flour, , $asker] = $this->world();
        $lines = [['stock_item_id' => $flour->id, 'qty' => 5]];
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->save($this->user('viewer'), null, $ask->id, $sup->id, null, null, $lines)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->save($asker, null, $sup->id, $ask->id, null, null, $lines)));       // not their site to ask for
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($asker, null, $ask->id, $ask->id, null, null, $lines)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($asker, null, $ask->id, 999, null, null, $lines)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($asker, null, $ask->id, $sup->id, $this->day(-1), null, $lines)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($asker, null, $ask->id, $sup->id, 'soon', null, $lines)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($asker, null, $ask->id, $sup->id, null, null, [])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($asker, null, $ask->id, $sup->id, null, null, [['stock_item_id' => $flour->id, 'qty' => 0]])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($asker, null, $ask->id, $sup->id, null, null, [['stock_item_id' => $flour->id, 'qty' => 1], ['stock_item_id' => $flour->id, 'qty' => 2]])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($asker, null, $ask->id, $sup->id, null, null, [['stock_item_id' => 999, 'qty' => 1]])));
        $r = $this->draft($svc, $asker, $ask, $sup, $lines);
        $this->assertSame('REQ-00001', $r->number);
        $svc->save($asker, $r, $ask->id, $sup->id, $this->day(3), 'Changed', [['stock_item_id' => $flour->id, 'qty' => 7]]);
        $this->assertSame(7.0, $r->refresh()->lines()->first()->qty_requested);
        $this->assertSame(1, $r->lines()->count());
        $svc->submit($asker, $r);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->save($asker, $r, $ask->id, $sup->id, null, null, $lines)));        // submitted: no edits
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->submit($asker, $r)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->submit($this->user('manager', ['all_sites' => false]), $r)));
    }

    public function test_the_supplying_site_approves_and_fulfilling_sends_a_transfer(): void
    {
        [$svc, $ask, $sup, $flour, $milk, $asker, $giver] = $this->world();
        $r = $this->draft($svc, $asker, $ask, $sup, [['stock_item_id' => $flour->id, 'qty' => 6], ['stock_item_id' => $milk->id, 'qty' => 2]]);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->approve($giver, $r)));                                          // still a draft
        $svc->submit($asker, $r);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->approve($asker, $r)));                                           // the asker cannot grant their own request
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->approve($this->user('viewer'), $r)));
        $lines = $r->lines()->get()->keyBy('stock_item_id');
        $this->assertSame('INVALID', $this->code(fn () => $svc->approve($giver, $r, [$lines[$flour->id]->id => 9])));              // more than asked
        $this->assertSame('INVALID', $this->code(fn () => $svc->approve($giver, $r, [$lines[$flour->id]->id => 4])));              // less, without a reason
        $this->assertSame('INVALID', $this->code(fn () => $svc->approve($giver, $r, [$lines[$flour->id]->id => 0, $lines[$milk->id]->id => 0], 'None')));
        $svc->approve($giver, $r, [$lines[$flour->id]->id => 4], 'Only 4 spare');
        $r->refresh();
        $this->assertSame('approved', $r->status);
        $this->assertSame('Only 4 spare', $r->status_reason);
        $this->assertSame(4.0, $lines[$flour->id]->refresh()->qty_approved);
        $this->assertSame(2.0, $lines[$milk->id]->refresh()->qty_approved);                                                         // blank means all
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->fulfil($asker, $r)));
        $svc->fulfil($giver, $r);
        $r->refresh();
        $this->assertSame('fulfilled', $r->status);
        $t = $svc->transferOf($r);
        $this->assertSame('sent', $t->status);
        $this->assertSame($sup->id, $t->from_site_id);
        $this->assertSame($ask->id, $t->to_site_id);
        $this->assertSame(6.0, (float) StockLedger::where('site_id', $sup->id)->where('stock_item_id', $flour->id)->sum('qty'));    // 10 - 4
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->fulfil($giver, $r)));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->cancel($asker, $r, 'Too late')));
        $this->assertDatabaseHas('audit_log', ['action' => 'requisition.fulfil']);
    }

    public function test_a_shortage_leaves_the_requisition_approved_and_moves_nothing(): void
    {
        [$svc, $ask, $sup, $flour, , $asker, $giver] = $this->world();
        $r = $this->draft($svc, $asker, $ask, $sup, [['stock_item_id' => $flour->id, 'qty' => 50]]);
        $svc->submit($asker, $r);
        $svc->approve($giver, $r);
        $this->assertSame('INSUFFICIENT_STOCK', $this->code(fn () => $svc->fulfil($giver, $r)));
        $this->assertSame('approved', $r->refresh()->status);
        $this->assertNull($r->transfer_id);
        $this->assertSame(0, \App\Models\StockTransfer::count());
        $this->assertSame(10.0, (float) StockLedger::where('site_id', $sup->id)->where('stock_item_id', $flour->id)->sum('qty'));
        $svc->cancel($giver, $r, 'Cannot supply that much');                                                                       // the supplier calls it off
        $this->assertSame('cancelled', $r->refresh()->status);
    }

    public function test_rejecting_cancelling_and_self_approval(): void
    {
        [$svc, $ask, $sup, $flour, , $asker, $giver] = $this->world();
        $lines = [['stock_item_id' => $flour->id, 'qty' => 2]];
        $r = $this->draft($svc, $asker, $ask, $sup, $lines);
        $this->assertSame('INVALID', $this->code(fn () => $svc->cancel($asker, $r, ' ')));
        $svc->cancel($asker, $r, 'Mistake');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->submit($asker, $r)));
        $x = $this->draft($svc, $asker, $ask, $sup, $lines);
        $svc->submit($asker, $x);
        $this->assertSame('INVALID', $this->code(fn () => $svc->reject($giver, $x, '')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->reject($asker, $x, 'No')));
        $svc->reject($giver, $x, 'Not this week');
        $this->assertSame('Not this week', $x->refresh()->status_reason);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->approve($giver, $x)));
        $w = $this->draft($svc, $asker, $ask, $sup, $lines);
        $svc->submit($asker, $w);
        $svc->cancel($asker, $w, 'Changed my mind');                                                                               // a submitted one may be withdrawn
        $this->assertSame('cancelled', $w->refresh()->status);
        // one person on both sites cannot approve what they asked for when two people are required
        Setting::put('require_second_approver', true);
        $both = $this->user('manager');
        $y = $this->draft($svc, $both, $ask, $sup, $lines);
        $svc->submit($both, $y);
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $svc->approve($both, $y)));
        $svc->approve($giver, $y);
        $this->assertSame('approved', $y->refresh()->status);
    }

    public function test_screens_render_and_are_guarded(): void
    {
        [$svc, $ask, $sup, $flour, , $asker, $giver] = $this->world();
        $r = $this->draft($svc, $asker, $ask, $sup, [['stock_item_id' => $flour->id, 'qty' => 2]]);
        $m = $this->user('owner');
        $s = $this->supplier();
        $l = $this->approved($s, [$flour->id => '10']);
        foreach (['req.index', 'req.new', 'spl.index', 'spl.new', 'spl.import.form', 'spl.compare'] as $name) {
            $this->actingAs($m)->get(route($name))->assertOk();
        }
        $this->actingAs($m)->get(route('req.show', $r))->assertOk()->assertSee($r->number);
        $this->actingAs($m)->get(route('spl.show', $l))->assertOk()->assertSee('Flour');
        $this->actingAs($m)->get(route('spl.history', $flour->id))->assertOk();
        $this->assertStringContainsString('text/csv', $this->actingAs($m)->get(route('spl.export', $l))->assertOk()->headers->get('Content-Type'));
        $this->assertStringContainsString('text/csv', $this->actingAs($m)->get(route('spl.compare', ['csv' => 1]))->assertOk()->headers->get('Content-Type'));
        $this->actingAs($this->user('viewer'))->get(route('req.index'))->assertStatus(403);
        $this->actingAs($this->user('viewer'))->get(route('spl.index'))->assertStatus(403);
        $this->actingAs($giver)->get(route('req.show', $r))->assertOk();                                                           // the supplying site can see it
        $other = $this->user('manager', ['all_sites' => false]);
        $this->actingAs($other)->get(route('req.show', $r))->assertStatus(403);
        $this->actingAs($asker)->post(route('req.act', [$r, 'submit']))->assertSessionHas('ok');
        $this->actingAs($asker)->post(route('req.act', [$r, 'approve']))->assertSessionHasErrors('form');
        $this->actingAs($giver)->post(route('req.act', [$r, 'approve']), ['approved' => []])->assertSessionHas('ok');
        $this->actingAs($giver)->post(route('req.act', [$r, 'fulfil']))->assertSessionHas('ok');
        $this->actingAs($m)->post(route('spl.store'), ['supplier_id' => $s->id, 'name' => 'UI list', 'effective_from' => $this->day(), 'lines' => [['stock_item_id' => $flour->id, 'price' => '11']]])->assertRedirect();
        $this->actingAs($m)->post(route('spl.store'), ['supplier_id' => $s->id, 'name' => 'Bad', 'effective_from' => $this->day(), 'lines' => []])->assertSessionHasErrors('form');
        $bad = UploadedFile::fake()->createWithContent('p.csv', "item_code,price\nNOPE,1\n");
        $this->actingAs($m)->post(route('spl.import'), ['supplier_id' => $s->id, 'name' => 'Imp', 'effective_from' => $this->day(), 'file' => $bad])->assertOk()->assertSee('Nothing was saved')->assertSee('NOPE');
        $good = UploadedFile::fake()->createWithContent('p.csv', "item_code,price\nFLOUR,2\n");
        $this->actingAs($m)->post(route('spl.import'), ['supplier_id' => $s->id, 'name' => 'Imp', 'effective_from' => $this->day(), 'file' => $good])->assertRedirect();
    }
}
