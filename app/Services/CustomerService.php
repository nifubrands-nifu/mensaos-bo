<?php

namespace App\Services;

use App\Models\ConsentRecord;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerContact;
use App\Models\CustomerMerge;
use App\Models\CustomerRequest;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer profiles for service (not marketing): stable ID, contacts, addresses, consent, duplicates and merge, data requests.
 *
 * Merging never rewrites history: the merged profile stays, marked "merged into" the survivor, with a full snapshot, so any record that points
 * at its ID still resolves (see resolve()). A merge can be undone while nothing has been merged into the survivor since. Consent is append-only;
 * the newest row per channel and purpose is the current answer. Addresses, delivery instructions and notes need customers.sensitive.
 * Customers are organisation-wide: they are not limited by site.
 */
class CustomerService
{
    public const CHANNELS = ['sms' => 'SMS', 'email' => 'Email', 'whatsapp' => 'WhatsApp', 'call' => 'Phone call', 'post' => 'Post'];
    public const PURPOSES = ['marketing' => 'Marketing', 'service' => 'Service messages', 'loyalty' => 'Loyalty'];
    public const CONSENT_SOURCES = ['customer' => 'Told us', 'staff' => 'Recorded by staff', 'pos' => 'At the till', 'paper' => 'Paper form', 'web' => 'Web form', 'import' => 'Import'];
    public const TYPES = ['person' => 'Person', 'company' => 'Company'];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function clip(mixed $v, int $max, string $field, bool $required = false): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            $required && $this->fail($field, 'This is required.');

            return null;
        }
        if (mb_strlen($v) > $max) {
            $this->fail($field, "At most $max characters.");
        }

        return $v;
    }

    /** Digits with country code for phones (a leading 0 becomes the default dialling code), lowercase for emails. */
    public static function normalize(string $kind, string $value): string
    {
        $value = trim($value);
        if ($kind === 'email') {
            return mb_strtolower($value);
        }
        $plus = str_starts_with($value, '+');
        $d = preg_replace('/\D+/', '', $value) ?? '';
        if (str_starts_with($d, '00')) {
            return substr($d, 2);
        }
        $dial = (string) config('backoffice.customers.default_dial', '254');
        if (! $plus && str_starts_with($d, '0')) {
            return $dial.substr($d, 1);
        }
        if (! $plus && strlen($d) === 9 && $dial === '254') {
            return $dial.$d;
        }

        return $d;
    }

    /** The customer who owns this phone number (a phone number is one guest's identity). Follows merges; a guest with a rewards account is preferred. */
    public function findByPhone(?string $phone): ?Customer
    {
        $n = self::normalize('phone', (string) $phone);
        if (strlen($n) < 9) {
            return null;
        }
        $ids = CustomerContact::whereIn('kind', ['phone', 'whatsapp'])->where('normalized', $n)->where('is_active', true)->pluck('customer_id');
        $cs = $ids->map(fn ($id) => $this->resolve((int) $id))->filter(fn ($c) => $c && $c->status === 'active')->unique('id');
        if ($cs->isEmpty()) {
            return null;
        }

        return $cs->first(fn ($c) => \App\Models\LoyaltyAccount::where('customer_id', $c->id)->exists()) ?: $cs->sortBy('id')->first();
    }

    /** The ways a stored phone number may be written, for finding rows that kept what the guest typed. @return list<string> */
    public static function phoneVariants(string $normalized): array
    {
        $out = [$normalized, '+'.$normalized];
        $dial = (string) config('backoffice.customers.default_dial', '254');
        if (str_starts_with($normalized, $dial)) {
            $nat = substr($normalized, strlen($dial));
            array_push($out, '0'.$nat, $nat, '+'.$dial.' '.$nat);
        }

        return array_values(array_unique($out));
    }

    private function checkContact(string $kind, string $value): void
    {
        if (! in_array($kind, ['phone', 'email', 'whatsapp'], true)) {
            $this->fail('kind', 'Choose phone, email or WhatsApp.');
        }
        if ($kind === 'email' ? ! filter_var($value, FILTER_VALIDATE_EMAIL) : strlen(self::normalize($kind, $value)) < 7) {
            $this->fail('value', $kind === 'email' ? 'That is not a valid email address.' : 'That phone number is too short.');
        }
    }

    // ------------------------------------------------------------ profile

    public function resolve(int $id): ?Customer
    {
        for ($i = 0; $i < 10; $i++) {
            $c = Customer::find($id);
            if (! $c || $c->status !== 'merged' || ! $c->merged_into_id) {
                return $c;
            }
            $id = $c->merged_into_id;
        }

        return null;
    }

    public function save(User $by, ?Customer $c, array $in): Customer
    {
        $this->need($by, 'customers.manage');
        if ($c && in_array($c->status, ['merged', 'erased'], true)) {
            throw new ApiError('A '.$c->status.' customer cannot be edited.', 'BAD_STATE', 409);
        }
        $type = $in['type'] ?? 'person';
        if (! isset(self::TYPES[$type])) {
            $this->fail('type', 'Choose person or company.');
        }
        $card = $this->clip($in['card_number'] ?? '', 40, 'card_number');
        if ($card && Customer::where('card_number', $card)->when($c, fn ($q) => $q->where('id', '!=', $c->id))->exists()) {
            $this->fail('card_number', 'That card number belongs to another customer.');
        }
        $data = ['type' => $type, 'display_name' => $this->clip($in['display_name'] ?? '', 120, 'display_name', true), 'legal_name' => $this->clip($in['legal_name'] ?? '', 160, 'legal_name'),
            'language' => $this->clip($in['language'] ?? '', 8, 'language'), 'card_number' => $card];
        if ($by->allows('customers.sensitive')) {
            $data['notes'] = $this->clip($in['notes'] ?? '', 2000, 'notes');
        }

        return DB::transaction(function () use ($by, $c, $data, $in) {
            $before = $c?->only(array_keys($data));
            if ($c) {
                $c->update($data);
            } else {
                $c = Customer::create($data + ['created_by' => $by->id, 'source' => in_array($in['source'] ?? 'staff', ['staff', 'pos', 'import', 'web', 'event'], true) ? ($in['source'] ?? 'staff') : 'staff']);
                $c->update(['number' => 'CUS-'.str_pad((string) $c->id, 6, '0', STR_PAD_LEFT)]);
            }
            Audit::record($before ? 'customer.update' : 'customer.create', 'customer', $c->id, $before, collect($data)->except('notes')->all());

            return $c;
        });
    }

    public function setStatus(User $by, Customer $c, string $status, ?string $reason = null): Customer
    {
        $this->need($by, 'customers.manage');
        if (! in_array($status, ['active', 'inactive'], true)) {
            $this->fail('status', 'Choose active or inactive.');
        }

        return DB::transaction(function () use ($by, $c, $status, $reason) {
            $c = Customer::lockForUpdate()->findOrFail($c->id);
            if (! in_array($c->status, ['active', 'inactive'], true)) {
                throw new ApiError('A '.$c->status.' customer cannot change status.', 'BAD_STATE', 409);
            }
            if ($status === 'inactive' && trim((string) $reason) === '') {
                $this->fail('reason', 'Give a reason.');
            }
            Audit::record('customer.'.$status, 'customer', $c->id, ['status' => $c->status], ['status' => $status], $reason);
            $c->update(['status' => $status]);

            return $c;
        });
    }

    // ------------------------------------------------------------ contacts and addresses

    public function addContact(User $by, Customer $c, array $in): CustomerContact
    {
        $this->need($by, 'customers.manage');
        $kind = (string) ($in['kind'] ?? '');
        $value = trim((string) ($in['value'] ?? ''));
        $this->checkContact($kind, $value);
        $norm = self::normalize($kind, $value);

        return DB::transaction(function () use ($by, $c, $kind, $value, $norm, $in) {
            $c = Customer::lockForUpdate()->findOrFail($c->id);
            if (! in_array($c->status, ['active', 'inactive'], true)) {
                throw new ApiError('A '.$c->status.' customer cannot be edited.', 'BAD_STATE', 409);
            }
            if (CustomerContact::where('customer_id', $c->id)->where('kind', $kind)->where('normalized', $norm)->where('is_active', true)->exists()) {
                $this->fail('value', 'This customer already has that contact.');
            }
            $first = ! CustomerContact::where('customer_id', $c->id)->where('kind', $kind)->where('is_active', true)->exists();
            $row = CustomerContact::create(['customer_id' => $c->id, 'kind' => $kind, 'value' => $value, 'normalized' => $norm, 'label' => $this->clip($in['label'] ?? '', 40, 'label'),
                'person_name' => $this->clip($in['person_name'] ?? '', 100, 'person_name'), 'is_primary' => $first]);
            Audit::record('customer.contact_add', 'customer', $c->id, null, ['kind' => $kind, 'normalized' => $norm]);

            return $row;
        });
    }

    public function removeContact(User $by, CustomerContact $k): void
    {
        $this->need($by, 'customers.manage');
        DB::transaction(function () use ($k) {
            $k = CustomerContact::lockForUpdate()->findOrFail($k->id);
            $k->update(['is_active' => false, 'is_primary' => false]);
            if (! CustomerContact::where('customer_id', $k->customer_id)->where('kind', $k->kind)->where('is_active', true)->where('is_primary', true)->exists()) {
                CustomerContact::where('customer_id', $k->customer_id)->where('kind', $k->kind)->where('is_active', true)->orderBy('id')->limit(1)->update(['is_primary' => true]);
            }
            Audit::record('customer.contact_remove', 'customer', $k->customer_id, ['kind' => $k->kind, 'normalized' => $k->normalized]);
        });
    }

    public function makePrimary(User $by, CustomerContact $k): void
    {
        $this->need($by, 'customers.manage');
        DB::transaction(function () use ($k) {
            $k = CustomerContact::lockForUpdate()->findOrFail($k->id);
            if (! $k->is_active) {
                throw new ApiError('That contact has been removed.', 'BAD_STATE', 409);
            }
            CustomerContact::where('customer_id', $k->customer_id)->where('kind', $k->kind)->update(['is_primary' => false]);
            $k->update(['is_primary' => true]);
        });
    }

    public function saveAddress(User $by, Customer $c, ?CustomerAddress $a, array $in): CustomerAddress
    {
        $this->need($by, 'customers.manage');
        $this->need($by, 'customers.sensitive');
        $country = strtoupper(trim((string) ($in['country'] ?? '')));
        if ($country !== '' && ! preg_match('/^[A-Z]{2}$/', $country)) {
            $this->fail('country', 'Use a 2-letter country code like KE.');
        }
        $data = ['label' => $this->clip($in['label'] ?? '', 40, 'label'), 'line1' => $this->clip($in['line1'] ?? '', 150, 'line1', true), 'line2' => $this->clip($in['line2'] ?? '', 150, 'line2'),
            'area' => $this->clip($in['area'] ?? '', 80, 'area'), 'city' => $this->clip($in['city'] ?? '', 80, 'city'), 'country' => $country ?: null, 'instructions' => $this->clip($in['instructions'] ?? '', 255, 'instructions')];

        return DB::transaction(function () use ($by, $c, $a, $data, $in) {
            $c = Customer::lockForUpdate()->findOrFail($c->id);
            if (! in_array($c->status, ['active', 'inactive'], true)) {
                throw new ApiError('A '.$c->status.' customer cannot be edited.', 'BAD_STATE', 409);
            }
            if ($a && $a->customer_id !== $c->id) {
                throw new ApiError('That address belongs to another customer.', 'FORBIDDEN', 403);
            }
            $a = $a ? tap($a)->update($data) : CustomerAddress::create($data + ['customer_id' => $c->id, 'is_default' => ! CustomerAddress::where('customer_id', $c->id)->where('is_active', true)->exists()]);
            if (filter_var($in['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                CustomerAddress::where('customer_id', $c->id)->update(['is_default' => false]);
                $a->update(['is_default' => true]);
            }
            Audit::record('customer.address_save', 'customer', $c->id, null, ['address' => $a->id]);

            return $a;
        });
    }

    public function removeAddress(User $by, CustomerAddress $a): void
    {
        $this->need($by, 'customers.manage');
        $this->need($by, 'customers.sensitive');
        $a->update(['is_active' => false, 'is_default' => false]);
        Audit::record('customer.address_remove', 'customer', $a->customer_id, null, ['address' => $a->id]);
    }

    // ------------------------------------------------------------ consent

    /** Record a consent answer. Always a new row; nothing is overwritten. */
    public function recordConsent(User $by, Customer $c, string $channel, string $purpose, bool $granted, string $source, ?string $evidence = null): ConsentRecord
    {
        $this->need($by, 'customers.manage');
        if (! isset(self::CHANNELS[$channel]) || ! isset(self::PURPOSES[$purpose]) || ! isset(self::CONSENT_SOURCES[$source])) {
            $this->fail('channel', 'Choose a channel, purpose and source from the lists.');
        }
        if (! in_array($c->status, ['active', 'inactive'], true)) {
            throw new ApiError('A '.$c->status.' customer cannot be edited.', 'BAD_STATE', 409);
        }
        $row = ConsentRecord::create(['customer_id' => $c->id, 'channel' => $channel, 'purpose' => $purpose, 'granted' => $granted, 'source' => $source, 'evidence' => $this->clip($evidence, 255, 'evidence'), 'recorded_by' => $by->id]);
        Audit::record('customer.consent', 'customer', $c->id, null, ['channel' => $channel, 'purpose' => $purpose, 'granted' => $granted, 'source' => $source]);

        return $row;
    }

    /** @return array<string, bool> "channel.purpose" => granted, for the newest answer of each. Unanswered pairs are absent: treat as not granted. */
    public function consentNow(int $customerId): array
    {
        $out = [];
        foreach (ConsentRecord::where('customer_id', $customerId)->orderBy('id')->get() as $r) {
            $out[$r->channel.'.'.$r->purpose] = $r->granted;
        }

        return $out;
    }

    /** May we send this customer this kind of message? No answer means no. */
    public function mayContact(int $customerId, string $channel, string $purpose): bool
    {
        return ($this->consentNow($customerId)["$channel.$purpose"] ?? false) === true;
    }

    // ------------------------------------------------------------ search and duplicates

    /** @return Builder<Customer> */
    public function search(?string $q, ?string $status = null): Builder
    {
        $q = trim((string) $q);
        $query = Customer::query()->when($status, fn ($x) => $x->where('status', $status), fn ($x) => $x->whereIn('status', ['active', 'inactive']));
        if ($q !== '') {
            $digits = preg_replace('/\D+/', '', $q);
            $norm = $digits !== '' && strlen($digits) >= 5 ? self::normalize('phone', $q) : null;
            $query->where(function ($w) use ($q, $norm) {
                $w->where('display_name', 'like', "%$q%")->orWhere('number', 'like', "%$q%")->orWhere('card_number', $q)->orWhere('legal_name', 'like', "%$q%")
                    ->orWhereIn('id', CustomerContact::where('normalized', mb_strtolower($q))->orWhere('value', 'like', "%$q%")->when($norm, fn ($x) => $x->orWhere('normalized', 'like', "%$norm%"))->select('customer_id'));
            });
        }

        return $query;
    }

    /**
     * Likely duplicate pairs among live customers: same phone or email, same card, or near-identical names. Dismissed pairs are left out.
     *
     * @return list<array{a: Customer, b: Customer, reasons: list<string>}>
     */
    public function duplicates(int $limit = 100): array
    {
        $pairs = [];
        $add = function (int $x, int $y, string $why) use (&$pairs) {
            [$lo, $hi] = $x < $y ? [$x, $y] : [$y, $x];
            $pairs["$lo-$hi"][] = $why;
        };
        $rows = CustomerContact::where('is_active', true)->whereIn('customer_id', Customer::whereIn('status', ['active', 'inactive'])->select('id'))->get(['customer_id', 'kind', 'normalized']);
        foreach ($rows->groupBy(fn ($r) => ($r->kind === 'email' ? 'email' : 'phone').':'.$r->normalized) as $key => $g) {
            $ids = $g->pluck('customer_id')->unique()->values();
            for ($i = 0; $i < $ids->count(); $i++) {
                for ($j = $i + 1; $j < $ids->count(); $j++) {
                    $add($ids[$i], $ids[$j], 'Same '.str_replace(':', ' ', explode(':', $key)[0] === 'email' ? 'email' : 'phone number'));
                }
            }
        }
        $names = Customer::whereIn('status', ['active', 'inactive'])->get(['id', 'display_name', 'type']);
        $byName = $names->groupBy(fn ($c) => $c->type.':'.preg_replace('/[^a-z0-9]+/', '', mb_strtolower($c->display_name)));
        foreach ($byName as $g) {
            $ids = $g->pluck('id')->values();
            for ($i = 0; $i < $ids->count(); $i++) {
                for ($j = $i + 1; $j < $ids->count(); $j++) {
                    $add($ids[$i], $ids[$j], 'Same name');
                }
            }
        }
        $dismissed = DB::table('customer_duplicate_dismissals')->get()->map(fn ($d) => $d->low_id.'-'.$d->high_id)->flip();
        $out = [];
        $all = Customer::whereIn('id', collect(array_keys($pairs))->flatMap(fn ($k) => explode('-', $k))->unique())->get()->keyBy('id');
        foreach ($pairs as $k => $why) {
            if (isset($dismissed[$k]) || count($out) >= $limit) {
                continue;
            }
            [$lo, $hi] = array_map('intval', explode('-', $k));
            $out[] = ['a' => $all[$lo], 'b' => $all[$hi], 'reasons' => array_values(array_unique($why))];
        }

        return $out;
    }

    public function dismiss(User $by, int $a, int $b): void
    {
        $this->need($by, 'customers.merge');
        [$lo, $hi] = $a < $b ? [$a, $b] : [$b, $a];
        if ($lo === $hi || Customer::whereIn('id', [$lo, $hi])->count() !== 2) {
            $this->fail('customer', 'Choose two different customers.');
        }
        DB::table('customer_duplicate_dismissals')->updateOrInsert(['low_id' => $lo, 'high_id' => $hi], ['dismissed_by' => $by->id, 'created_at' => now(), 'updated_at' => now()]);
        Audit::record('customer.not_duplicate', 'customer', $lo, null, ['other' => $hi]);
    }

    // ------------------------------------------------------------ merge

    /** Fold $merged into $survivor. Contacts and addresses move across (and remember where from); the merged profile is kept, marked merged, with a snapshot. */
    public function merge(User $by, int $survivorId, int $mergedId, string $reason): CustomerMerge
    {
        $this->need($by, 'customers.merge');
        if ($survivorId === $mergedId) {
            $this->fail('merged', 'Choose two different customers.');
        }
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason for the merge.');
        }

        return DB::transaction(function () use ($by, $survivorId, $mergedId, $reason) {
            [$first, $second] = $survivorId < $mergedId ? [$survivorId, $mergedId] : [$mergedId, $survivorId];
            $locked = Customer::whereIn('id', [$first, $second])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($msg = CustomerPrograms::blocker($mergedId)) {
                throw new ApiError($msg, 'BAD_STATE', 409);
            }
            $s = $locked[$survivorId] ?? null;
            $m = $locked[$mergedId] ?? null;
            if (! $s || ! $m || ! in_array($s->status, ['active', 'inactive'], true) || ! in_array($m->status, ['active', 'inactive'], true)) {
                throw new ApiError('Both customers must be live (not merged or erased).', 'BAD_STATE', 409);
            }
            $snap = ['customer' => $m->toArray(), 'contacts' => CustomerContact::where('customer_id', $m->id)->get()->toArray(), 'addresses' => CustomerAddress::where('customer_id', $m->id)->get()->toArray(),
                'survivor_before' => $s->only(['display_name', 'legal_name', 'language', 'card_number', 'status'])];
            $have = CustomerContact::where('customer_id', $s->id)->where('is_active', true)->get()->map(fn ($k) => $k->kind.':'.$k->normalized)->flip();
            foreach (CustomerContact::where('customer_id', $m->id)->get() as $k) {
                if ($k->is_active && isset($have[$k->kind.':'.$k->normalized])) {
                    $k->update(['is_active' => false, 'is_primary' => false]);   // the survivor already has it
                    continue;
                }
                $k->update(['customer_id' => $s->id, 'origin_customer_id' => $m->id, 'is_primary' => false]);
            }
            CustomerAddress::where('customer_id', $m->id)->update(['customer_id' => $s->id, 'origin_customer_id' => $m->id, 'is_default' => false]);
            // The survivor keeps its own card; a card only the merged profile had moves across.
            $card = $m->card_number;
            $m->update(['status' => 'merged', 'merged_into_id' => $s->id, 'card_number' => null]);
            if ($card && ! $s->card_number) {
                $s->update(['card_number' => $card]);
                $snap['card_moved'] = $card;
            }
            foreach (['phone', 'email', 'whatsapp'] as $kind) {
                if (! CustomerContact::where('customer_id', $s->id)->where('kind', $kind)->where('is_active', true)->where('is_primary', true)->exists()) {
                    CustomerContact::where('customer_id', $s->id)->where('kind', $kind)->where('is_active', true)->orderBy('id')->limit(1)->update(['is_primary' => true]);
                }
            }
            if (! CustomerAddress::where('customer_id', $s->id)->where('is_default', true)->where('is_active', true)->exists()) {
                CustomerAddress::where('customer_id', $s->id)->where('is_active', true)->orderBy('id')->limit(1)->update(['is_default' => true]);
            }
            ConsentRecord::where('customer_id', $m->id)->get()->each(fn ($r) => ConsentRecord::create(['customer_id' => $s->id, 'channel' => $r->channel, 'purpose' => $r->purpose, 'granted' => $r->granted, 'source' => $r->source, 'evidence' => 'Carried from '.$m->number, 'recorded_by' => $by->id, 'created_at' => $r->created_at]));
            // Consent copied from the merged profile is older than anything the survivor said since, so replay in time order: restore the newest answer per pair.
            $this->settleConsent($s->id);
            $row = CustomerMerge::create(['survivor_id' => $s->id, 'merged_id' => $m->id, 'snapshot' => $snap, 'reason' => mb_substr(trim($reason), 0, 255), 'merged_by' => $by->id]);
            Audit::record('customer.merge', 'customer', $s->id, null, ['merged' => $m->number, 'merge' => $row->id], $reason);

            return $row;
        });
    }

    /** After a merge, make the current consent the newest answer by time for each channel and purpose (copies carry their original times). */
    private function settleConsent(int $customerId): void
    {
        $rows = ConsentRecord::where('customer_id', $customerId)->orderBy('created_at')->orderBy('id')->get();
        $latest = [];
        foreach ($rows as $r) {
            $latest[$r->channel.'.'.$r->purpose] = $r;
        }
        foreach ($latest as $r) {
            $newest = ConsentRecord::where('customer_id', $customerId)->where('channel', $r->channel)->where('purpose', $r->purpose)->orderByDesc('id')->first();
            if ($newest->id !== $r->id && $newest->granted !== $r->granted) {
                ConsentRecord::create(['customer_id' => $customerId, 'channel' => $r->channel, 'purpose' => $r->purpose, 'granted' => $r->granted, 'source' => 'staff', 'evidence' => 'Settled after merge: newest answer kept', 'recorded_by' => null]);
            }
        }
    }

    /** Reverse a merge while nothing has been merged into the survivor afterwards. */
    public function unmerge(User $by, CustomerMerge $merge, string $reason): void
    {
        $this->need($by, 'customers.merge');
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }
        DB::transaction(function () use ($by, $merge, $reason) {
            $merge = CustomerMerge::lockForUpdate()->findOrFail($merge->id);
            if ($merge->undone_at) {
                throw new ApiError('That merge was already undone.', 'BAD_STATE', 409);
            }
            if (CustomerMerge::where('survivor_id', $merge->survivor_id)->where('id', '>', $merge->id)->whereNull('undone_at')->exists()) {
                throw new ApiError('Another customer was merged into this one afterwards. Undo that merge first.', 'BAD_STATE', 409);
            }
            $m = Customer::lockForUpdate()->findOrFail($merge->merged_id);
            $s = Customer::lockForUpdate()->findOrFail($merge->survivor_id);
            if ($m->status !== 'merged' || (int) $m->merged_into_id !== $s->id) {
                throw new ApiError('The merged customer is no longer in that state.', 'BAD_STATE', 409);
            }
            $snap = $merge->snapshot;
            $card = $snap['customer']['card_number'] ?? null;
            if ($card && Customer::where('card_number', $card)->where('id', '!=', $m->id)->exists() && ($snap['card_moved'] ?? null) !== $card) {
                $card = null;
            }
            if (($snap['card_moved'] ?? null) && $s->card_number === $snap['card_moved']) {
                $s->update(['card_number' => null]);
            }
            CustomerContact::where('customer_id', $s->id)->where('origin_customer_id', $m->id)->update(['customer_id' => $m->id, 'origin_customer_id' => null]);
            CustomerAddress::where('customer_id', $s->id)->where('origin_customer_id', $m->id)->update(['customer_id' => $m->id, 'origin_customer_id' => null]);
            foreach ($snap['contacts'] as $k) {   // contacts that were switched off as already held by the survivor come back to the merged profile
                CustomerContact::where('id', $k['id'])->where('customer_id', $m->id)->update(['is_active' => $k['is_active'], 'is_primary' => $k['is_primary']]);
            }
            $m->update(['status' => $snap['customer']['status'] ?? 'active', 'merged_into_id' => null, 'card_number' => $card]);
            $merge->update(['undone_at' => now(), 'undone_by' => $by->id]);
            Audit::record('customer.unmerge', 'customer', $s->id, null, ['restored' => $m->number, 'merge' => $merge->id], $reason);
        });
    }

    // ------------------------------------------------------------ data requests

    public function openRequest(User $by, Customer $c, string $kind, ?string $note): CustomerRequest
    {
        $this->need($by, 'customers.manage');
        if (! in_array($kind, ['export', 'correction', 'erasure'], true)) {
            $this->fail('kind', 'Choose export, correction or erasure.');
        }
        $r = CustomerRequest::create(['customer_id' => $c->id, 'kind' => $kind, 'note' => $this->clip($note, 500, 'note'), 'opened_by' => $by->id]);
        Audit::record('customer.request_open', 'customer', $c->id, null, ['kind' => $kind, 'request' => $r->id]);

        return $r;
    }

    public function closeRequest(User $by, CustomerRequest $r, string $status, string $outcome): CustomerRequest
    {
        $this->need($by, 'customers.manage');
        if (! in_array($status, ['done', 'refused'], true) || trim($outcome) === '') {
            $this->fail('outcome', 'Choose done or refused and say what was decided.');
        }
        if ($r->status !== 'open') {
            throw new ApiError('That request is already closed.', 'BAD_STATE', 409);
        }
        $r->update(['status' => $status, 'outcome' => mb_substr(trim($outcome), 0, 255), 'closed_by' => $by->id, 'closed_at' => now()]);
        Audit::record('customer.request_close', 'customer', $r->customer_id, null, ['request' => $r->id, 'status' => $status], $outcome);

        return $r;
    }

    /** Everything held about the customer, for a data-access request. Audited. */
    public function exportData(User $by, Customer $c): array
    {
        $this->need($by, 'customers.sensitive');
        Audit::record('customer.export', 'customer', $c->id, null, null);

        return [
            'customer' => $c->only(['number', 'type', 'display_name', 'legal_name', 'language', 'notes', 'card_number', 'status', 'source', 'created_at']),
            'contacts' => CustomerContact::where('customer_id', $c->id)->get(['kind', 'value', 'label', 'person_name', 'is_primary', 'is_active'])->toArray(),
            'addresses' => CustomerAddress::where('customer_id', $c->id)->get(['label', 'line1', 'line2', 'area', 'city', 'country', 'instructions', 'is_default', 'is_active'])->toArray(),
            'consent_history' => ConsentRecord::where('customer_id', $c->id)->orderBy('id')->get(['channel', 'purpose', 'granted', 'source', 'evidence', 'created_at'])->toArray(),
            'merged_from' => CustomerMerge::where('survivor_id', $c->id)->whereNull('undone_at')->pluck('merged_id')->all(),
        ];
    }

    /** Erase personal details but keep the ID, so transaction history still points at something. Not undoable. */
    public function erase(User $by, Customer $c, string $reason): Customer
    {
        $this->need($by, 'customers.erase');
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason (the request or the retention rule).');
        }

        return DB::transaction(function () use ($by, $c, $reason) {
            $c = Customer::lockForUpdate()->findOrFail($c->id);
            if ($c->status === 'erased') {
                throw new ApiError('That customer is already erased.', 'BAD_STATE', 409);
            }
            if ($msg = CustomerPrograms::blocker($c->id)) {
                throw new ApiError($msg, 'BAD_STATE', 409);
            }
            if (CustomerMerge::where('survivor_id', $c->id)->whereNull('undone_at')->exists()) {
                // customers merged into this one are part of the same person: erase them too
                foreach (CustomerMerge::where('survivor_id', $c->id)->whereNull('undone_at')->pluck('merged_id') as $mid) {
                    $this->wipe(Customer::lockForUpdate()->find($mid));
                }
            }
            $this->wipe($c);
            Audit::record('customer.erase', 'customer', $c->id, null, ['number' => $c->number], $reason);

            return $c;
        });
    }

    private function wipe(?Customer $c): void
    {
        if (! $c) {
            return;
        }
        CustomerContact::where('customer_id', $c->id)->orWhere('origin_customer_id', $c->id)->delete();
        CustomerAddress::where('customer_id', $c->id)->orWhere('origin_customer_id', $c->id)->delete();
        ConsentRecord::where('customer_id', $c->id)->delete();
        $c->update(['display_name' => 'Erased customer', 'legal_name' => null, 'notes' => null, 'card_number' => null, 'language' => null, 'status' => 'erased', 'erased_at' => now()]);
    }

    /** Inactive for this many months (default from config): candidates for the retention review. */
    public function retentionCandidates(int $months): \Illuminate\Support\Collection
    {
        $cut = now()->subMonths($months);

        return Customer::whereIn('status', ['active', 'inactive'])->where(fn ($q) => $q->whereNull('last_activity_at')->where('created_at', '<', $cut)->orWhere('last_activity_at', '<', $cut))->orderBy('created_at')->limit(500)->get();
    }

    // ------------------------------------------------------------ import / export

    public const IMPORT_COLUMNS = ['display_name', 'type', 'phone', 'email', 'language', 'card_number', 'notes'];

    /**
     * Check a CSV (header row: display_name, type, phone, email, language, card_number, notes) without saving anything.
     * Each row is "new", or "skip" with the reason (invalid, or looks like an existing customer by phone, email or card).
     *
     * @return array{rows: list<array{line: int, status: string, message: string, data: array}>, new: int, skipped: int}
     */
    public function importPreview(User $by, string $csv): array
    {
        $this->need($by, 'customers.manage');
        $lines = preg_split('/\r\n|\n|\r/', trim($csv)) ?: [];
        $head = array_map(fn ($h) => strtolower(trim($h)), str_getcsv((string) array_shift($lines)));
        if (! in_array('display_name', $head, true)) {
            $this->fail('file', 'The first row must be a header that includes display_name.');
        }
        if (count($lines) > 2000) {
            $this->fail('file', 'At most 2000 rows at a time.');
        }
        $out = [];
        $seen = [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line);
            $row = array_combine($head, array_pad(array_slice($cells, 0, count($head)), count($head), '')) ?: [];
            $row = array_map(fn ($v) => trim((string) $v), $row);
            $n = $i + 2;
            $msg = null;
            $name = $row['display_name'] ?? '';
            $type = ($row['type'] ?? '') ?: 'person';
            if ($name === '' || mb_strlen($name) > 120) {
                $msg = 'Name is missing or too long.';
            } elseif (! isset(self::TYPES[$type])) {
                $msg = 'Type must be person or company.';
            }
            $keys = [];
            foreach (['phone', 'email'] as $k) {
                if (! $msg && ($row[$k] ?? '') !== '') {
                    if ($k === 'email' ? ! filter_var($row[$k], FILTER_VALIDATE_EMAIL) : strlen(self::normalize('phone', $row[$k])) < 7) {
                        $msg = "The $k is not valid.";
                    } else {
                        $keys[] = ($k === 'email' ? 'email' : 'phone').':'.self::normalize($k, $row[$k]);
                    }
                }
            }
            if (! $msg && ($row['card_number'] ?? '') !== '' && Customer::where('card_number', $row['card_number'])->exists()) {
                $msg = 'Card number already belongs to a customer.';
            }
            if (! $msg) {
                foreach ($keys as $key) {
                    [$k, $norm] = explode(':', $key, 2);
                    $hit = CustomerContact::where('is_active', true)->where('normalized', $norm)->where('kind', $k === 'email' ? '=' : '!=', 'email')->first();
                    if ($hit || isset($seen[$key])) {
                        $msg = 'Looks like an existing customer ('.($hit ? Customer::find($hit->customer_id)?->number : 'earlier row '.$seen[$key]).').';
                        break;
                    }
                }
            }
            if (! $msg) {
                foreach ($keys as $key) {
                    $seen[$key] = $n;
                }
            }
            $out[] = ['line' => $n, 'status' => $msg ? 'skip' : 'new', 'message' => $msg ?? '', 'data' => $row + ['type' => $type]];
        }

        return ['rows' => $out, 'new' => count(array_filter($out, fn ($r) => $r['status'] === 'new')), 'skipped' => count(array_filter($out, fn ($r) => $r['status'] === 'skip'))];
    }

    /** Save the "new" rows of a preview, all or nothing. Re-checks first, so a stale preview cannot create duplicates. */
    public function importApply(User $by, string $csv): array
    {
        $p = $this->importPreview($by, $csv);

        return DB::transaction(function () use ($by, $p) {
            $made = 0;
            foreach ($p['rows'] as $r) {
                if ($r['status'] !== 'new') {
                    continue;
                }
                $d = $r['data'];
                $c = $this->save($by, null, ['display_name' => $d['display_name'], 'type' => $d['type'], 'language' => $d['language'] ?? '', 'card_number' => $d['card_number'] ?? '', 'notes' => $d['notes'] ?? '', 'source' => 'import']);
                foreach (['phone', 'email'] as $k) {
                    ($d[$k] ?? '') !== '' && $this->addContact($by, $c, ['kind' => $k, 'value' => $d[$k]]);
                }
                $made++;
            }
            Audit::record('customer.import', 'customer', null, null, ['created' => $made, 'skipped' => $p['skipped']]);

            return ['created' => $made, 'skipped' => $p['skipped'], 'rows' => $p['rows']];
        });
    }

    public function exportCsv(User $by): string
    {
        $this->need($by, 'customers.view');
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['number', 'display_name', 'type', 'status', 'phone', 'email', 'language', 'card_number']);
        foreach (Customer::whereIn('status', ['active', 'inactive'])->orderBy('id')->cursor() as $c) {
            $k = CustomerContact::where('customer_id', $c->id)->where('is_active', true)->orderByDesc('is_primary')->get();
            fputcsv($out, [$c->number, $c->display_name, $c->type, $c->status, $k->firstWhere('kind', '!=', 'email')?->value, $k->firstWhere('kind', 'email')?->value, $c->language, $c->card_number]);
        }
        Audit::record('customer.export_all', 'customer', null, null, null);
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
