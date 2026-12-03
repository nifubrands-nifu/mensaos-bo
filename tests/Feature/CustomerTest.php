<?php

namespace Tests\Feature;

use App\Models\ConsentRecord;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\CustomerMerge;
use App\Services\CustomerService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 13d: customer profiles, contacts, consent, duplicates, merge and undo, data requests, import. */
class CustomerTest extends TestCase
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

    private function svc(): CustomerService
    {
        return app(CustomerService::class);
    }

    private function make($by, string $name, array $extra = []): Customer
    {
        $c = $this->svc()->save($by, null, ['display_name' => $name] + $extra);
        foreach (['phone', 'email'] as $k) {
            isset($extra[$k]) && $this->svc()->addContact($by, $c, ['kind' => $k, 'value' => $extra[$k]]);
        }

        return $c->refresh();
    }

    public function test_numbers_are_stable_and_phones_are_normalised(): void
    {
        $m = $this->user('manager');
        $c = $this->make($m, 'Wanjiru Kamau', ['phone' => '0712 345 678']);
        $this->assertSame('CUS-'.str_pad((string) $c->id, 6, '0', STR_PAD_LEFT), $c->number);
        $this->assertSame('254712345678', CustomerContact::where('customer_id', $c->id)->value('normalized'));
        $this->assertSame('254712345678', CustomerService::normalize('phone', '+254 712-345678'));
        $this->assertSame('254712345678', CustomerService::normalize('phone', '712345678'));
        $this->assertSame('a@b.co', CustomerService::normalize('email', ' A@B.co '));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->addContact($m, $c, ['kind' => 'phone', 'value' => '123'])));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->addContact($m, $c, ['kind' => 'email', 'value' => 'nope'])));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->addContact($m, $c, ['kind' => 'phone', 'value' => '+254 712 345 678'])));   // already held
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->save($m, null, ['display_name' => ''])));
    }

    public function test_permissions_and_sensitive_fields(): void
    {
        $m = $this->user('manager');
        $viewer = $this->user('viewer');
        $acct = $this->user('accountant');   // may view, not edit
        $c = $this->make($m, 'Otieno');
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->save($viewer, null, ['display_name' => 'X'])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->save($acct, null, ['display_name' => 'X'])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->saveAddress($acct, $c, null, ['line1' => 'Gate 1'])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->exportData($acct, $c)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->erase($m, $c, 'x')));   // managers cannot erase
        $this->svc()->saveAddress($m, $c, null, ['line1' => 'Gate 1', 'instructions' => 'Code 1234', 'country' => 'ke']);
        $this->assertSame('KE', \App\Models\CustomerAddress::where('customer_id', $c->id)->value('country'));
        $this->actingAs($viewer)->get(route('customers.index'))->assertForbidden();
        $this->actingAs($acct)->get(route('customers.show', $c))->assertOk()->assertDontSee('Code 1234');
        $this->actingAs($m)->get(route('customers.show', $c))->assertOk()->assertSee('Code 1234');
        $this->actingAs($acct)->get(route('customers.new'))->assertForbidden();
    }

    public function test_consent_is_append_only_and_defaults_to_no(): void
    {
        $m = $this->user('manager');
        $c = $this->make($m, 'Amina');
        $s = $this->svc();
        $this->assertFalse($s->mayContact($c->id, 'sms', 'marketing'));
        $s->recordConsent($m, $c, 'sms', 'marketing', true, 'paper', 'Form 12');
        $this->assertTrue($s->mayContact($c->id, 'sms', 'marketing'));
        $this->assertFalse($s->mayContact($c->id, 'email', 'marketing'));
        $s->recordConsent($m, $c, 'sms', 'marketing', false, 'customer');
        $this->assertFalse($s->mayContact($c->id, 'sms', 'marketing'));
        $this->assertSame(2, ConsentRecord::where('customer_id', $c->id)->count());
        $this->assertSame('INVALID', $this->code(fn () => $s->recordConsent($m, $c, 'pigeon', 'marketing', true, 'staff')));
    }

    public function test_duplicates_are_found_and_can_be_dismissed(): void
    {
        $m = $this->user('manager');
        $a = $this->make($m, 'John Mwangi', ['phone' => '0700111222']);
        $b = $this->make($m, 'J. Mwangi', ['phone' => '+254700111222']);
        $c = $this->make($m, 'Someone Else', ['phone' => '0700999888']);
        $d = $this->make($m, 'John  Mwangi');   // same name as $a
        $pairs = collect($this->svc()->duplicates());
        $this->assertTrue($pairs->contains(fn ($p) => [$p['a']->id, $p['b']->id] === [$a->id, $b->id]));
        $this->assertTrue($pairs->contains(fn ($p) => [$p['a']->id, $p['b']->id] === [$a->id, $d->id]));
        $this->assertFalse($pairs->contains(fn ($p) => in_array($c->id, [$p['a']->id, $p['b']->id], true)));
        $this->svc()->dismiss($m, $b->id, $a->id);
        $this->assertFalse(collect($this->svc()->duplicates())->contains(fn ($p) => [$p['a']->id, $p['b']->id] === [$a->id, $b->id]));
    }

    public function test_merge_keeps_history_resolves_the_old_id_and_can_be_undone(): void
    {
        $m = $this->user('manager');
        $s = $this->svc();
        $a = $this->make($m, 'John Mwangi', ['phone' => '0700111222', 'card_number' => 'CARD-A']);
        $b = $this->make($m, 'Johnny Mwangi', ['phone' => '0700111222', 'email' => 'john@example.com', 'card_number' => 'CARD-B']);
        $s->saveAddress($m, $b, null, ['line1' => 'Old address']);
        $s->recordConsent($m, $b, 'email', 'marketing', true, 'web');
        $this->assertSame('INVALID', $this->code(fn () => $s->merge($m, $a->id, $b->id, '  ')));
        $this->assertSame('INVALID', $this->code(fn () => $s->merge($m, $a->id, $a->id, 'same')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $s->merge($this->user('accountant'), $a->id, $b->id, 'x')));
        $merge = $s->merge($m, $a->id, $b->id, 'Same person');
        $b->refresh();
        $a->refresh();
        $this->assertSame('merged', $b->status);
        $this->assertSame($a->id, $b->merged_into_id);
        $this->assertSame($a->id, $s->resolve($b->id)->id);   // old references still land on the survivor
        $this->assertSame('Johnny Mwangi', $b->display_name);   // history is not rewritten
        $this->assertSame('CARD-A', $a->card_number);
        $this->assertNull($b->card_number);
        $this->assertTrue($s->mayContact($a->id, 'email', 'marketing'));
        $this->assertSame(1, CustomerContact::where('customer_id', $a->id)->where('kind', 'phone')->where('is_active', true)->count());   // the shared number is not doubled
        $this->assertSame(1, CustomerContact::where('customer_id', $a->id)->where('kind', 'email')->where('is_primary', true)->count());
        $this->assertSame('BAD_STATE', $this->code(fn () => $s->merge($m, $a->id, $b->id, 'again')));
        $this->assertSame('BAD_STATE', $this->code(fn () => $s->save($m, $b, ['display_name' => 'Edit a merged one'])));

        $s->unmerge($m, $merge, 'Two different people');
        $b->refresh();
        $this->assertSame('active', $b->status);
        $this->assertNull($b->merged_into_id);
        $this->assertSame('CARD-B', $b->card_number);
        $this->assertSame(2, CustomerContact::where('customer_id', $b->id)->where('is_active', true)->count());
        $this->assertSame(1, \App\Models\CustomerAddress::where('customer_id', $b->id)->count());
        $this->assertSame('BAD_STATE', $this->code(fn () => $s->unmerge($m, $merge->refresh(), 'twice')));
        $this->assertNotNull(CustomerMerge::find($merge->id)->undone_at);
    }

    public function test_requests_export_and_erase(): void
    {
        $m = $this->user('manager');
        $boss = $this->user('owner');
        $s = $this->svc();
        $c = $this->make($m, 'Faith Njeri', ['phone' => '0711000111', 'email' => 'faith@example.com', 'card_number' => 'C-9']);
        $s->saveAddress($m, $c, null, ['line1' => 'Plot 5']);
        $data = $s->exportData($m, $c);
        $this->assertSame('Faith Njeri', $data['customer']['display_name']);
        $this->assertCount(2, $data['contacts']);
        $req = $s->openRequest($m, $c, 'erasure', 'Asked by email');
        $this->assertSame('INVALID', $this->code(fn () => $s->closeRequest($m, $req, 'done', '')));
        $s->closeRequest($m, $req, 'done', 'Erased');
        $this->assertSame('BAD_STATE', $this->code(fn () => $s->closeRequest($m, $req->refresh(), 'done', 'again')));
        $this->assertSame('INVALID', $this->code(fn () => $s->erase($boss, $c, '')));
        $s->erase($boss, $c, 'Customer request');
        $c->refresh();
        $this->assertSame('erased', $c->status);
        $this->assertSame('Erased customer', $c->display_name);
        $this->assertNull($c->card_number);
        $this->assertSame(0, CustomerContact::where('customer_id', $c->id)->count());
        $this->assertSame('BAD_STATE', $this->code(fn () => $s->erase($boss, $c, 'again')));
        $this->assertNotNull($c->number);   // the ID stays so history still points at something
    }

    public function test_import_reports_row_errors_and_skips_duplicates(): void
    {
        $m = $this->user('manager');
        $s = $this->svc();
        $this->make($m, 'Existing', ['phone' => '0700000001']);
        $csv = "display_name,type,phone,email,language,card_number,notes\n"
            ."New One,person,0700000002,one@example.com,en,,\n"
            .",person,0700000003,,,,\n"                    // no name
            ."Dup Phone,person,+254700000001,,,,\n"          // existing customer
            ."Bad Email,person,,not-an-email,,,\n"
            ."Twin A,person,0700000009,,,,\n"
            ."Twin B,person,0700000009,,,,\n"                // same as the row before
            ."Acme Ltd,company,,billing@acme.test,,,\n"
            ."Bad Type,robot,,,,,\n";
        $p = $s->importPreview($m, $csv);
        $this->assertSame(3, $p['new']);
        $this->assertSame(5, $p['skipped']);
        $this->assertSame(1, Customer::count());   // a preview saves nothing
        $this->assertSame('skip', $p['rows'][1]['status']);
        $this->assertStringContainsString('existing customer', $p['rows'][2]['message']);
        $res = $s->importApply($m, $csv);
        $this->assertSame(3, $res['created']);
        $this->assertSame(4, Customer::count());
        $again = $s->importApply($m, $csv);   // a second run creates nothing
        $this->assertSame(0, $again['created']);
        $this->assertSame('INVALID', $this->code(fn () => $s->importPreview($m, "name\nX")));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $s->importPreview($this->user('accountant'), $csv)));
        $this->assertStringContainsString('Acme Ltd', $s->exportCsv($m));
    }

    public function test_pages_render(): void
    {
        $m = $this->user('manager');
        $c = $this->make($m, 'Page Test', ['phone' => '0700555666']);
        foreach (['customers.index', 'customers.duplicates', 'customers.retention', 'customers.import.form', 'customers.new'] as $r) {
            $this->actingAs($m)->get(route($r))->assertOk();
        }
        $this->actingAs($m)->get(route('customers.show', $c))->assertOk()->assertSee('Page Test');
        $this->actingAs($m)->get(route('customers.index', ['q' => '0700555666']))->assertOk()->assertSee('Page Test');
        $this->actingAs($m)->post(route('customers.consent', $c), ['channel' => 'sms', 'purpose' => 'marketing', 'granted' => '1', 'source' => 'staff'])->assertSessionHas('ok');
        $this->actingAs($m)->post(route('customers.consent', $c), ['channel' => 'x', 'purpose' => 'marketing', 'granted' => '1', 'source' => 'staff'])->assertSessionHasErrors('form');
    }
}
