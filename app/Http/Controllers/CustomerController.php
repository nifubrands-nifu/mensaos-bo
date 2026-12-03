<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\AuditEntry;
use App\Models\ConsentRecord;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerContact;
use App\Models\CustomerMerge;
use App\Models\CustomerRequest;
use App\Services\Audit;
use App\Services\CustomerService;
use Illuminate\Http\Request;

/** Customer directory: profiles, contacts, addresses, consent, duplicates, merge, data requests, import. */
class CustomerController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly CustomerService $svc) {}

    /** Run the action first; only a success gets the confirmation message. */
    private function done(string $message, callable $fn)
    {
        return $this->guard(function () use ($message, $fn) {
            $fn();

            return back()->with('ok', $message);
        });
    }

    public function index(Request $r)
    {
        $rows = $this->svc->search($r->input('q'), $r->input('status'))->orderBy('display_name')->limit(300)->get();
        $phones = CustomerContact::whereIn('customer_id', $rows->pluck('id'))->where('is_active', true)->where('is_primary', true)->get()->groupBy('customer_id');

        $growth = [];
        for ($i = 11; $i >= 0; $i--) {
            $growth[now()->subMonthsNoOverflow($i)->format('M y')] = 0;
        }
        foreach (\App\Models\Customer::where('created_at', '>=', now()->subMonthsNoOverflow(11)->startOfMonth())->pluck('created_at') as $c) {
            $k = $c->format('M y');
            isset($growth[$k]) && $growth[$k]++;
        }
        $byStatus = \App\Models\Customer::selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->map(fn ($v) => (int) $v)->all();

        return view('customers.index', ['growth' => array_sum($growth) ? $growth : [], 'byStatus' => $byStatus, 'rows' => $rows, 'contacts' => $phones, 'q' => $r->input('q'), 'status' => $r->input('status'), 'dupes' => count($this->svc->duplicates(200)), 'canManage' => $r->user()->allows('customers.manage'), 'canMerge' => $r->user()->allows('customers.merge')]);
    }

    public function form(Request $r, ?Customer $customer = null)
    {
        return view('customers.form', ['c' => $customer, 'types' => CustomerService::TYPES, 'sensitive' => $r->user()->allows('customers.sensitive')]);
    }

    public function save(Request $r, ?Customer $customer = null)
    {
        return $this->guard(function () use ($r, $customer) {
            $c = $this->svc->save($r->user(), $customer, $r->all());
            if (! $customer && $r->filled('phone')) {
                $this->svc->addContact($r->user(), $c, ['kind' => 'phone', 'value' => $r->input('phone')]);
            }
            if (! $customer && $r->filled('email')) {
                $this->svc->addContact($r->user(), $c, ['kind' => 'email', 'value' => $r->input('email')]);
            }

            return redirect()->route('customers.show', $c)->with('ok', 'Saved.');
        });
    }

    public function show(Request $r, Customer $customer)
    {
        $u = $r->user();
        $sens = $u->allows('customers.sensitive');
        $sens && Audit::record('customer.view_sensitive', 'customer', $customer->id, null, null);
        $c = $customer;

        return view('customers.show', [
            'c' => $c, 'into' => $c->merged_into_id ? Customer::find($c->merged_into_id) : null, 'contacts' => CustomerContact::where('customer_id', $c->id)->where('is_active', true)->orderBy('kind')->orderByDesc('is_primary')->get(),
            'addresses' => $sens ? CustomerAddress::where('customer_id', $c->id)->where('is_active', true)->orderByDesc('is_default')->get() : collect(), 'sensitive' => $sens,
            'consent' => $this->svc->consentNow($c->id), 'consentLog' => ConsentRecord::where('customer_id', $c->id)->orderByDesc('id')->limit(30)->get(), 'channels' => CustomerService::CHANNELS, 'purposes' => CustomerService::PURPOSES, 'sources' => CustomerService::CONSENT_SOURCES,
            'merges' => CustomerMerge::where('survivor_id', $c->id)->orderByDesc('id')->get(), 'requests' => CustomerRequest::where('customer_id', $c->id)->orderByDesc('id')->get(), 'numbers' => Customer::pluck('number', 'id'),
            'history' => AuditEntry::where('entity_type', 'customer')->where('entity_id', (string) $c->id)->orderByDesc('id')->limit(40)->get(),
            'canManage' => $u->allows('customers.manage'), 'canMerge' => $u->allows('customers.merge'), 'canErase' => $u->allows('customers.erase'),
        ]);
    }

    public function status(Request $r, Customer $customer, string $status)
    {
        return $this->done('Done.', fn () => $this->svc->setStatus($r->user(), $customer, $status, $r->input('reason')));
    }

    public function addContact(Request $r, Customer $customer)
    {
        return $this->done('Contact added.', fn () => $this->svc->addContact($r->user(), $customer, $r->all()));
    }

    public function removeContact(Request $r, CustomerContact $contact)
    {
        return $this->done('Contact removed.', fn () => $this->svc->removeContact($r->user(), $contact));
    }

    public function primaryContact(Request $r, CustomerContact $contact)
    {
        return $this->done('Done.', fn () => $this->svc->makePrimary($r->user(), $contact));
    }

    public function saveAddress(Request $r, Customer $customer)
    {
        return $this->done('Address saved.', fn () => $this->svc->saveAddress($r->user(), $customer, $r->filled('id') ? CustomerAddress::find($r->input('id')) : null, $r->all()));
    }

    public function removeAddress(Request $r, CustomerAddress $address)
    {
        return $this->done('Address removed.', fn () => $this->svc->removeAddress($r->user(), $address));
    }

    public function consent(Request $r, Customer $customer)
    {
        return $this->done('Consent recorded.', fn () => $this->svc->recordConsent($r->user(), $customer, (string) $r->input('channel'), (string) $r->input('purpose'), $r->input('granted') === '1', (string) $r->input('source'), $r->input('evidence')));
    }

    public function duplicates(Request $r)
    {
        return view('customers.duplicates', ['pairs' => $this->svc->duplicates(), 'canMerge' => $r->user()->allows('customers.merge')]);
    }

    public function dismiss(Request $r)
    {
        return $this->done('Marked as not a duplicate.', fn () => $this->svc->dismiss($r->user(), (int) $r->input('a'), (int) $r->input('b')));
    }

    public function merge(Request $r)
    {
        return $this->guard(function () use ($r) {
            $m = $this->svc->merge($r->user(), (int) $r->input('survivor'), (int) $r->input('merged'), (string) $r->input('reason'));

            return redirect()->route('customers.show', $m->survivor_id)->with('ok', 'Merged. The old profile is kept and points here.');
        });
    }

    public function unmerge(Request $r, CustomerMerge $merge)
    {
        return $this->done('Merge undone.', fn () => $this->svc->unmerge($r->user(), $merge, (string) $r->input('reason')));
    }

    public function openRequest(Request $r, Customer $customer)
    {
        return $this->done('Request logged.', fn () => $this->svc->openRequest($r->user(), $customer, (string) $r->input('kind'), $r->input('note')));
    }

    public function closeRequest(Request $r, CustomerRequest $creq)
    {
        return $this->done('Request closed.', fn () => $this->svc->closeRequest($r->user(), $creq, (string) $r->input('status'), (string) $r->input('outcome')));
    }

    public function export(Request $r, Customer $customer)
    {
        return response()->json($this->svc->exportData($r->user(), $customer), 200, ['Content-Disposition' => 'attachment; filename="'.$customer->number.'.json"'], JSON_PRETTY_PRINT);
    }

    public function erase(Request $r, Customer $customer)
    {
        return $this->done('Personal details erased.', fn () => $this->svc->erase($r->user(), $customer, (string) $r->input('reason')));
    }

    public function importForm()
    {
        return view('customers.import', ['preview' => null, 'csv' => '', 'columns' => CustomerService::IMPORT_COLUMNS]);
    }

    public function import(Request $r)
    {
        return $this->guard(function () use ($r) {
            $csv = $r->hasFile('file') ? (string) file_get_contents($r->file('file')->getRealPath()) : (string) $r->input('csv');
            if ($r->input('apply')) {
                $res = $this->svc->importApply($r->user(), $csv);

                return view('customers.import', ['preview' => ['rows' => $res['rows'], 'new' => $res['created'], 'skipped' => $res['skipped']], 'csv' => '', 'columns' => CustomerService::IMPORT_COLUMNS, 'done' => true]);
            }

            return view('customers.import', ['preview' => $this->svc->importPreview($r->user(), $csv), 'csv' => $csv, 'columns' => CustomerService::IMPORT_COLUMNS]);
        });
    }

    public function exportAll(Request $r)
    {
        return response($this->svc->exportCsv($r->user()), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="customers.csv"']);
    }

    public function retention(Request $r)
    {
        return view('customers.retention', ['months' => (int) config('backoffice.customers.retention_months', 36), 'rows' => $this->svc->retentionCandidates((int) config('backoffice.customers.retention_months', 36))]);
    }
}
