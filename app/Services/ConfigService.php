<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Draft configuration for the Sale Manager entities. Validated against config/entities.php; never deleted, only retired. */
class ConfigService
{
    /** @return array<string, mixed> */
    public static function def(string $entity, ?ConfigEntry $self = null): array
    {
        $d = config("entities.$entity") ?? throw new ApiError('Unknown configuration type.', 'UNKNOWN_ENTITY', 404);
        foreach ($d['fields'] as $k => $f) {
            if (isset($f['options_from'])) {
                $d['fields'][$k]['options'] = match ($f['options_from']) {
                    'category' => self::categoryPaths($entity === 'category' ? $self : null),
                    'storage' => self::storageNames(),
                    'employee' => self::employeeNames(),
                    default => self::activeNames($f['options_from']),
                };
            }
        }

        return $d;
    }

    /** The stores already created in Inventory, as code => "Kitchen store (KIT) · Main site". The same code on several sites is listed once with every site named. @return array<string, string> */
    public static function storageNames(): array
    {
        $out = [];
        foreach (\App\Models\Storage::with('site')->where('is_active', true)->orderBy('name')->get()->groupBy(fn ($s) => strtoupper($s->code)) as $code => $rows) {
            $out[$code] = $rows->first()->name.' ('.$code.') · '.$rows->map(fn ($s) => $s->site?->name)->filter()->unique()->implode(', ');
        }

        return $out;
    }

    /** People who can be given a staff account: employee number => "Name (number)". Ended employees are left out. @return array<string, string> */
    public static function employeeNames(): array
    {
        return \App\Models\Employee::whereNotNull('number')->whereNotIn('status', ['left'])->orderBy('display_name')->get(['number', 'display_name'])
            ->mapWithKeys(fn ($e) => [strtoupper($e->number) => $e->display_name.' ('.$e->number.')'])->all();
    }

    /** Active rows of an entity as code => name (for the dropdowns on items). @return array<string, string> */
    public static function activeNames(string $entity): array
    {
        return ConfigEntry::where('entity', $entity)->where('is_active', true)->orderBy('name')->pluck('name', 'code')->all();
    }

    /** The next code in a prefix's run: CAT-0001, CAT-0002… one above the highest number ever used (retired rows count, so a number is never reused). */
    public static function nextCode(string $entity, string $prefix): string
    {
        $max = 0;
        foreach (ConfigEntry::where('entity', $entity)->where('code', 'like', $prefix.'-%')->pluck('code') as $c) {
            if (preg_match('/^'.preg_quote($prefix, '/').'-(\d+)$/', $c, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return sprintf('%s-%04d', $prefix, $max + 1);
    }

    /**
     * Active categories as code => "Drinks > Alcoholic > Beers", in tree order. When editing a category, it and everything below it are left out,
     * so it can never be made its own ancestor.
     *
     * @return array<string, string>
     */
    public static function categoryPaths(?ConfigEntry $self = null): array
    {
        $rows = ConfigEntry::where('entity', 'category')->where('is_active', true)->get()->keyBy('code');
        $path = function (string $code) use ($rows): array {
            $out = [];
            $seen = [];
            while ($code && isset($rows[$code]) && ! isset($seen[$code])) {
                $seen[$code] = true;
                array_unshift($out, $rows[$code]->name);
                $code = (string) ($rows[$code]->data['parent'] ?? '');
            }

            return $out;
        };
        $lineage = function (string $code) use ($rows): array {
            $out = [];
            while ($code && isset($rows[$code]) && ! in_array($code, $out, true)) {
                $out[] = $code;
                $code = (string) ($rows[$code]->data['parent'] ?? '');
            }

            return $out;
        };
        $list = [];
        foreach ($rows as $code => $r) {
            if ($self && in_array($self->code, $lineage($code), true)) {
                continue;
            }
            $list[$code] = $path($code);
        }
        uasort($list, fn ($a, $b) => strcasecmp(implode("\x01", $a), implode("\x01", $b)));

        return array_map(fn ($p) => implode(' > ', $p), $list);
    }

    /**
     * @param  array<string, mixed>  $in
     */
    public function save(User $by, string $entity, ?ConfigEntry $e, array $in, ?int $expectedRevision = null): ConfigEntry
    {
        if (! $by->allows('config.edit')) {
            throw new ApiError('You may not change configuration.', 'FORBIDDEN', 403);
        }
        $def = self::def($entity, $e);
        if ($e && $expectedRevision !== null && $e->revision !== $expectedRevision) {
            throw new ApiError('Someone else changed this while you were editing. Reload and try again.', 'CONFLICT', 409);
        }
        $errors = [];

        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            $errors['name'] = 'Give it a name.';
        }
        $data = [];
        foreach ($def['fields'] as $key => $f) {
            $raw = $in[$key] ?? null;
            $type = $f['type'];
            if ($type === 'image') {
                $keep = $e?->data[$key] ?? null;
                $file = request()->file($key);
                if ($file && $file->isValid()) {
                    try {
                        $keep = app(MenuImageService::class)->fromUpload($by, $file);
                    } catch (ApiError $x) {
                        $errors[$key] = $x->getMessage();
                    }
                } elseif ($file) {
                    $errors[$key] = 'The picture did not upload (is it larger than the server allows?).';
                } elseif (filter_var($in[$key.'_remove'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $keep = null;
                }
                $data[$key] = $keep;
                continue;
            }
            if ($type === 'multiselect') {
                // Lists made from other rows hold upper-case codes; a fixed list (such as the jobs of a device) keeps its own spelling.
                $norm = isset($f['options_from']) ? fn ($x) => strtoupper(trim((string) $x)) : fn ($x) => trim((string) $x);
                $vals = array_values(array_unique(array_filter(array_map($norm, (array) $raw), fn ($x) => $x !== '')));
                if ($bad = array_diff($vals, array_map('strval', array_keys($f['options'] ?? [])))) {
                    $errors[$key] = $f['label'].': '.implode(', ', $bad).' is not an active '.(isset($f['options_from']) ? (config("entities.{$f['options_from']}.singular") ?? 'choice') : 'choice').'.';
                }
                $data[$key] = $vals;
                continue;
            }
            if ($type === 'bool') {
                $data[$key] = filter_var($raw, FILTER_VALIDATE_BOOLEAN);
                continue;
            }
            $raw = is_string($raw) ? trim($raw) : $raw;
            if ($raw === null || $raw === '') {
                if (! empty($f['required'])) {
                    $errors[$key] = $f['label'].' is required.';
                }
                $data[$key] = null;
                continue;
            }
            switch ($type) {
                case 'number':
                case 'int':
                    if (! is_numeric($raw) || ($type === 'int' && (string) (int) $raw !== (string) $raw)) {
                        $errors[$key] = $f['label'].' must be a '.($type === 'int' ? 'whole ' : '').'number.';
                        break;
                    }
                    $n = $type === 'int' ? (int) $raw : (float) $raw;
                    if (isset($f['min']) && $n < $f['min']) {
                        $errors[$key] = $f['label'].' cannot be below '.$f['min'].'.';
                    } elseif (isset($f['max']) && $n > $f['max']) {
                        $errors[$key] = $f['label'].' cannot be above '.$f['max'].'.';
                    }
                    $data[$key] = $n;
                    break;
                case 'select':
                    if (isset($f['options_from'])) {
                        $raw = strtoupper((string) $raw);
                    }
                    if (! array_key_exists((string) $raw, $f['options'])) {
                        $errors[$key] = 'Choose a valid '.mb_strtolower($f['label']).'.';
                    }
                    $data[$key] = (string) $raw;
                    break;
                case 'color':
                    $hex = strtolower((string) $raw);
                    if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $hex, $m)) {
                        $hex = '#'.$m[1].$m[1].$m[2].$m[2].$m[3].$m[3];
                    }
                    if (! preg_match('/^#[0-9a-f]{6}$/', $hex)) {
                        $errors[$key] = $f['label'].': use a colour like #c0392b.';
                    }
                    $data[$key] = $hex;
                    break;
                case 'code':
                    $data[$key] = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $raw));
                    if ($data[$key] === '') {
                        $errors[$key] = $f['label'].' is not valid.';
                    }
                    break;
                case 'textarea':
                    $data[$key] = mb_substr(trim(preg_replace('/\R/', "\n", (string) $raw)), 0, 4000);
                    break;
                default:
                    $data[$key] = mb_substr((string) $raw, 0, 250);
            }
        }

        $from = $this->date($in['effective_from'] ?? null, $errors, 'effective_from');
        $to = $this->date($in['effective_to'] ?? null, $errors, 'effective_to');
        if ($from && $to && $to->lte($from)) {
            $errors['effective_to'] = 'The end must be after the start.';
        }

        $siteIds = [];
        if (! empty($def['scope'])) {
            $siteIds = array_values(array_unique(array_map('intval', (array) ($in['site_ids'] ?? []))));
            if ($siteIds && Site::whereIn('id', $siteIds)->count() !== count($siteIds)) {
                $errors['site_ids'] = 'One of the chosen sites does not exist.';
            }
            // A scoped editor may only scope to sites they can see.
            foreach ($siteIds as $sid) {
                if (! $by->canSeeSite($sid)) {
                    $errors['site_ids'] = 'You cannot scope configuration to a site you do not manage.';
                }
            }
            if (! $siteIds && $by->siteIds() !== null) {
                $errors['site_ids'] = 'Choose the site(s) this applies to.';
            }
        }

        $this->entityRules($entity, $data, $e, $errors, $name);

        // The code identifies the row everywhere (POS, reports): letters, digits, dash, underscore. Fixed once created.
        if (! empty($def['auto_code'])) {
            $code = $e?->code ?? (isset($def['fields']['base'])
                ? strtoupper(($data['base'] ?? 'X').'-'.($data['quote'] ?? 'X').'-'.($from ?? now())->utc()->format('YmdHis'))
                : strtoupper(substr(str_replace('_', '', $entity), 0, 4).'-'.now()->utc()->format('ymdHis').'-'.\Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(5))));   // rows made by the system: unique even within one second
        } else {
            $code = $e?->code ?? strtoupper(trim((string) ($in['code'] ?? '')));
            if (! $e && $code === '' && ! empty($def['code_prefix'])) {
                $code = self::nextCode($entity, $def['code_prefix']);   // left blank: the next number in line
                $generated = true;
            } elseif (! $e && $code === '' && $name !== '') {
                $base = substr(strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-')), 0, 36);   // no numbering for this kind: the name makes the code
                $code = $base;
                for ($n = 2; $base !== '' && ConfigEntry::where('entity', $entity)->where('code', $code)->exists(); $n++) {
                    $code = $base.'-'.$n;
                }
            }
            if (! $e && ! preg_match('/^[A-Z0-9][A-Z0-9_-]{0,39}$/', $code)) {
                $errors['code'] = 'Use 1–40 letters, digits, dashes or underscores.';
            }
        }
        if (! $e && ! isset($errors['code']) && ConfigEntry::where('entity', $entity)->where('code', $code)->exists()) {
            $errors['code'] = 'That code is already used.';
        }
        if ($entity === 'item' && $name !== '' && ConfigEntry::where('entity', 'item')->where('is_active', true)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($e, fn ($q) => $q->where('id', '!=', $e->id))->exists()) {
            $errors['name'] = 'There is already an item with that name.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $before = $e?->snapshot();
        $attrs = ['name' => mb_substr($name, 0, 120), 'data' => $data, 'site_ids' => $siteIds ?: null, 'effective_from' => $from, 'effective_to' => $to, 'updated_by' => $by->id];
        if ($e) {
            if (! $this->canTouch($by, $e)) {
                throw new ApiError('This applies to sites you do not manage.', 'FORBIDDEN', 403);
            }
            $e->update($attrs + ['revision' => $e->revision + 1]);
        } else {
            for ($try = 0;; $try++) {
                try {
                    $e = ConfigEntry::create($attrs + ['entity' => $entity, 'code' => $code, 'is_active' => true, 'revision' => 1, 'created_by' => $by->id]);
                    break;
                } catch (\Illuminate\Database\UniqueConstraintViolationException $x) {
                    if (empty($generated) || $try >= 4) {
                        throw $x;
                    }
                    $code = self::nextCode($entity, $def['code_prefix']);   // two people saved at once and took the same number: take the next
                }
            }
        }
        if ($entity === 'price_list' && $before) {   // the prices on a list follow the list's sites
            ConfigEntry::where('entity', 'list_price')->get()->filter(fn ($r) => ($r->data['price_list'] ?? null) === $e->code && $r->site_ids !== $e->site_ids)
                ->each(fn ($r) => $r->update(['site_ids' => $e->site_ids, 'revision' => $r->revision + 1, 'updated_by' => $by->id]));
        }
        Audit::record($before ? 'config.updated' : 'config.created', $entity, $e->code, $before, $e->snapshot());
        if (! $before && $entity === 'house_account') {
            app(HouseAccounts::class)->startOff($e, $by);   // a new account for a suspended or departed employee starts switched off
        }

        return $e->refresh();
    }

    public function toggle(User $by, ConfigEntry $e, ?string $reason = null): ConfigEntry
    {
        if (! $by->allows('config.edit') || ! $this->canTouch($by, $e)) {
            throw new ApiError('You may not change this.', 'FORBIDDEN', 403);
        }
        if ($e->is_active && $e->entity === 'currency' && ($e->data['is_base'] ?? false)) {
            throw new ApiError('Choose another base currency before switching this one off.', 'BASE_CURRENCY', 409);
        }
        if ($e->entity === 'category') {
            $this->categoryToggleRules($e);
        } elseif ($e->is_active && in_array($e->entity, ['size_scale', 'modifier_group', 'production_place'], true)) {
            $this->usedByItemsRules($e);
            $e->entity === 'production_place' && $this->usedBySetupRules($e, 'place');
        } elseif ($e->is_active && $e->entity === 'device') {
            $this->usedBySetupRules($e, 'printer');
        }
        $before = $e->snapshot();
        $e->update(['is_active' => ! $e->is_active, 'revision' => $e->revision + 1, 'updated_by' => $by->id]);
        Audit::record($e->is_active ? 'config.activated' : 'config.retired', $e->entity, $e->code, $before, $e->snapshot(), $reason);

        return $e;
    }

    private function uniqueName(string $entity, string $name, ?ConfigEntry $e, array &$errors, string $msg): void
    {
        $nm = mb_strtolower($name);
        if ($nm !== '' && ConfigEntry::where('entity', $entity)->where('is_active', true)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->get()->contains(fn ($r) => mb_strtolower($r->name) === $nm)) {
            $errors['name'] = $msg;
        }
    }

    /** A scale or group cannot be retired while an active item still uses it. */
    private function usedByItemsRules(ConfigEntry $e): void
    {
        $field = ['size_scale' => 'size_scale', 'production_place' => 'production_place'][$e->entity] ?? 'modifier_groups';
        $items = ConfigEntry::where('entity', 'item')->where('is_active', true)->get()->filter(fn ($i) => in_array($e->code, (array) ($i->data[$field] ?? []), true) || ($i->data[$field] ?? null) === $e->code);
        if ($items->isNotEmpty()) {
            throw new ApiError('Items still use it ('.$items->pluck('name')->take(5)->join(', ').'). Change those items first.', 'IN_USE', 409);
        }
        if ($e->entity === 'production_place') {
            $groups = ConfigEntry::where('entity', 'modifier_group')->where('is_active', true)->get()->filter(fn ($g) => ($g->data['production_mode'] ?? '') === 'own_place' && ($g->data['production_place'] ?? null) === $e->code);
            if ($groups->isNotEmpty()) {
                throw new ApiError('Modifier groups still use it ('.$groups->pluck('name')->take(5)->join(', ').'). Change those groups first.', 'IN_USE', 409);
            }
        }
    }

    /** A device or a production place cannot be retired while an active production place setup still uses it. */
    private function usedBySetupRules(ConfigEntry $e, string $field): void
    {
        $uses = ConfigEntry::where('entity', 'place_setup')->where('is_active', true)->get()->filter(fn ($o) => $field === 'place'
            ? ($o->data['place'] ?? null) === $e->code
            : in_array($e->code, array_merge([$o->data['printer'] ?? null, $o->data['backup_printer'] ?? null], (array) ($o->data['printer_duplicates'] ?? [])), true));
        if ($uses->isNotEmpty()) {
            throw new ApiError('Production place setups still use it ('.$uses->pluck('name')->take(5)->join(', ').'). Change those first.', 'IN_USE', 409);
        }
    }

    private function categoryToggleRules(ConfigEntry $e): void
    {
        if ($e->is_active) {   // retiring
            $kids = ConfigEntry::where('entity', 'category')->where('is_active', true)->get()->filter(fn ($c) => strtoupper((string) ($c->data['parent'] ?? '')) === $e->code);
            if ($kids->isNotEmpty()) {
                throw new ApiError('Move or retire its sub-categories first: '.$kids->pluck('name')->take(5)->join(', ').'.', 'CATEGORY_HAS_CHILDREN', 409);
            }
            $items = ConfigEntry::where('entity', 'item')->where('is_active', true)->get()->filter(fn ($i) => in_array($e->code, (array) ($i->data['categories'] ?? []), true));
            if ($items->isNotEmpty()) {
                throw new ApiError('Items are still listed in it ('.$items->pluck('name')->take(5)->join(', ').'). Move or retire them first.', 'CATEGORY_HAS_ITEMS', 409);
            }
        } elseif (($p = strtoupper((string) ($e->data['parent'] ?? ''))) !== '' && ! ConfigEntry::where('entity', 'category')->where('code', $p)->where('is_active', true)->exists()) {
            throw new ApiError('Its parent category is retired. Switch the parent on first, or move this one.', 'PARENT_RETIRED', 409);
        }
    }

    /** A user limited to some sites may only touch rows scoped entirely within them. */
    public function canTouch(User $u, ConfigEntry $e): bool
    {
        $mine = $u->siteIds();
        if ($mine === null) {
            return true;
        }

        return ! empty($e->site_ids) && ! array_diff($e->site_ids, $mine);
    }

    /** @param array<string, mixed> $data @param array<string, string> $errors */
    /** Floor sections: sane prefix, labels that fit the POS, no two active sections numbering the same table at the same site. */
    private function floorRules(array $data, ?ConfigEntry $e, array &$errors, string $name): void
    {
        $prefix = (string) ($data['table_prefix'] ?? '');
        if ($prefix !== '' && ! preg_match('/^[A-Za-z0-9]{1,6}$/', $prefix)) {
            $errors['table_prefix'] = 'The prefix may use letters and digits only, up to 6.';

            return;
        }
        if (isset($data['urgent_minutes'], $data['flag_minutes']) && $data['urgent_minutes'] <= $data['flag_minutes']) {
            $errors['urgent_minutes'] = 'Urgent must come after the flag time.';
        }
        $mine = FloorLabels::make($data);
        if ($mine === []) {
            return;
        }
        $others = ConfigEntry::where('entity', 'floor_section')->where('is_active', true)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->get();
        if ($others->contains(fn ($o) => mb_strtolower($o->name) === mb_strtolower($name))) {
            $errors['name'] = 'There is already a floor section with that name.';
        }
        $mySites = array_map('intval', (array) request()->input('site_ids', []));
        foreach ($others as $o) {
            $shared = ! $o->site_ids || ! $mySites || array_intersect($o->site_ids, $mySites);   // an unscoped row applies to every site
            if ($shared && ($clash = array_intersect(array_map('mb_strtolower', $mine), array_map('mb_strtolower', FloorLabels::make($o->data ?? []))))) {
                $errors['first_number'] = 'Table '.reset($clash).' is already numbered in "'.$o->name.'". Change the prefix or the range so tables are unique.';
                break;
            }
        }
    }

    private const ROLE_TYPES = ['receipt_printer' => ['printer'], 'kitchen_printer' => ['printer'], 'label_printer' => ['printer'], 'cash_drawer' => ['cash_drawer', 'printer'], 'customer_display' => ['display'], 'scanner' => ['scanner'], 'scale' => ['scale'],
        'payment_terminal' => ['payment_terminal'], 'biometric' => ['biometric']];

    /** @return list<int> the sites a row is being saved for (the form's site choice) */
    private static function sitesOfRequest(): array
    {
        return array_values(array_filter(array_map('intval', (array) request()->input('site_ids', []))));
    }

    /** Do two site lists meet? An empty list is every site. */
    private static function sitesMeet(?array $a, array $b): bool
    {
        return ! $a || ! $b || (bool) array_intersect($a, $b);
    }

    /** Devices: an address where one is needed, a type that fits each job, and one device per job at a site. */
    private function deviceRules(array $data, ?ConfigEntry $e, array &$errors): void
    {
        $sites = self::sitesOfRequest();
        if (! $sites) {
            $errors['site_ids'] = 'Choose the site this device belongs to: devices are reached from the tills of one site.';
        }
        $driver = (string) ($data['driver'] ?? '');
        $type = (string) ($data['type'] ?? '');
        if (in_array($driver, ['escpos-network', 'tcp'], true) && trim((string) ($data['host'] ?? '')) === '') {
            $errors['host'] = 'A network device needs its IP address or host name.';
        } elseif (! empty($data['host']) && ! filter_var($data['host'], FILTER_VALIDATE_IP) && ! preg_match('/^[a-z0-9]([a-z0-9.-]{0,118}[a-z0-9])?$/i', (string) $data['host'])) {
            $errors['host'] = 'The address must be an IP address or a host name.';
        }
        if ($driver === 'cups' && trim((string) ($data['queue'] ?? '')) === '') {
            $errors['queue'] = 'Give the name of the printer as installed on the till.';
        }
        foreach ((array) ($data['roles'] ?? []) as $role) {
            if (! in_array($type, self::ROLE_TYPES[$role] ?? [], true)) {
                $errors['roles'] = 'A '.($type ?: 'device').' cannot do the job "'.str_replace('_', ' ', (string) $role).'".';
                break;
            }
        }
        $others = ConfigEntry::where('entity', 'device')->where('is_active', true)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->get()->filter(fn ($o) => self::sitesMeet($o->site_ids, $sites));
        if (! empty($data['serial']) && $others->contains(fn ($o) => mb_strtolower((string) ($o->data['serial'] ?? '')) === mb_strtolower((string) $data['serial']))) {
            $errors['serial'] = 'Another device already has that serial number.';
        }
        foreach ((array) ($data['roles'] ?? []) as $role) {
            $clash = $others->first(fn ($o) => in_array($role, (array) ($o->data['roles'] ?? []), true)
                && (trim((string) ($o->data['terminal'] ?? '')) === '' || trim((string) ($data['terminal'] ?? '')) === '' || mb_strtolower(trim((string) $o->data['terminal'])) === mb_strtolower(trim((string) $data['terminal']))));
            if ($clash && ! isset($errors['roles'])) {
                $errors['roles'] = $clash->name.' already does the job "'.str_replace('_', ' ', (string) $role).'" there. Take it off that device first.';
            }
        }
    }

    /** Production place setup: one per site and target, a store that exists at the site, and printers of that site. */
    private function placeSetupRules(array $data, ?ConfigEntry $e, array &$errors): void
    {
        $sites = self::sitesOfRequest();
        if (! $sites) {
            $errors['site_ids'] = 'Choose the site: stores and printers belong to a site.';
        }
        $target = (string) ($data['target'] ?? '');
        $place = (string) ($data['place'] ?? '');
        if ($target === 'place' && ($place === '' || ! ConfigEntry::where('entity', 'production_place')->where('code', $place)->where('is_active', true)->exists())) {
            $errors['place'] = 'Choose the production place this sets up.';
        }
        if ($target !== 'place' && ! empty($data['storage'])) {
            $errors['storage'] = 'A store is set for a production place only.';
        }
        $same = ConfigEntry::where('entity', 'place_setup')->where('is_active', true)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->get()
            ->first(fn ($o) => ($o->data['target'] ?? '') === $target && ($target !== 'place' || ($o->data['place'] ?? '') === $place) && self::sitesMeet($o->site_ids, $sites));
        if ($same) {
            $errors['target'] = 'This site already has that set up ('.$same->code.'). Change that one instead.';
        }
        if (! empty($data['storage']) && $sites) {
            $codes = \App\Models\Storage::whereIn('site_id', $sites)->where('purpose', 'revenue')->where('is_active', true)->pluck('code')->map(fn ($c) => mb_strtolower($c))->all();
            if (! in_array(mb_strtolower(trim((string) $data['storage'])), $codes, true)) {
                $errors['storage'] = 'That site has no revenue store with that code'.($codes ? ' (it has: '.strtoupper(implode(', ', $codes)).').' : '. Add one under Inventory > Storages first.');
            }
        }
        $ids = array_values(array_filter(array_merge([$data['printer'] ?? null, $data['backup_printer'] ?? null], (array) ($data['printer_duplicates'] ?? []))));
        $devices = ConfigEntry::where('entity', 'device')->where('is_active', true)->whereIn('code', $ids)->get()->keyBy('code');
        foreach (['printer', 'backup_printer', 'printer_duplicates'] as $f) {
            foreach (array_filter((array) ($data[$f] ?? [])) as $c) {
                $d = $devices[$c] ?? null;
                if (! $d || ($d->data['type'] ?? '') !== 'printer' || ! self::sitesMeet($d->site_ids, $sites)) {
                    $errors[$f] = 'Choose printers added under Devices & printers for this site.';
                    break;
                }
            }
        }
        $main = $data['printer'] ?? null;
        if ($main && (($data['backup_printer'] ?? null) === $main || in_array($main, (array) ($data['printer_duplicates'] ?? []), true))) {
            $errors['printer_duplicates'] = 'The main printer cannot also be its own duplicate or backup.';
        }
    }

    private function entityRules(string $entity, array $data, ?ConfigEntry $e, array &$errors, string $name = ''): void
    {
        if ($entity === 'currency') {
            if (($data['is_base'] ?? false)) {
                $other = ConfigEntry::where('entity', 'currency')->where('is_active', true)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->get()->first(fn ($c) => $c->data['is_base'] ?? false);
                if ($other) {
                    $errors['is_base'] = $other->name.' is already the base currency. Switch it off there first.';
                }
            }
        } elseif ($entity === 'exchange_rate' && ($data['base'] ?? null) && ($data['base'] === ($data['quote'] ?? null))) {
            $errors['quote'] = 'The two currencies must differ.';
        } elseif ($entity === 'category') {
            $parent = strtoupper((string) ($data['parent'] ?? ''));
            $siblings = ConfigEntry::where('entity', 'category')->where('is_active', true)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->get()
                ->filter(fn ($c) => strtoupper((string) ($c->data['parent'] ?? '')) === $parent);
            if ($siblings->contains(fn ($c) => mb_strtolower($c->name) === mb_strtolower($name))) {
                $errors['name'] = 'There is already a category with that name at this level.';
            }
            if ($parent !== '') {
                if (! ConfigEntry::where('entity', 'category')->where('code', $parent)->where('is_active', true)->exists()) {
                    $errors['parent'] = 'Choose an existing, active parent category.';
                } elseif ($e && $parent === $e->code) {
                    $errors['parent'] = 'A category cannot be its own parent.';
                } elseif ($e && ! array_key_exists($parent, self::categoryPaths($e))) {
                    $errors['parent'] = 'A category cannot be moved under one of its own sub-categories.';
                } elseif (substr_count((self::categoryPaths()[$parent] ?? ''), ' > ') >= 7) {
                    $errors['parent'] = 'Categories can be nested at most 8 levels deep.';
                }
            }
        } elseif ($entity === 'delivery_zone') {
            $shape = $data['shape'] ?? 'district';
            if ($shape === 'radius' && empty($data['radius_m'])) {
                $errors['radius_m'] = 'Give the radius in metres.';
            }
            if ($shape === 'polygon' && (($pts = Geo::polygon((string) ($data['polygon'] ?? ''))) === null || count($pts) < 3)) {
                $errors['polygon'] = 'An area needs at least three corners, one "latitude,longitude" per line.';
            }
            if (trim((string) ($data['fee_tiers'] ?? '')) !== '' && Geo::tiers((string) $data['fee_tiers']) === null) {
                $errors['fee_tiers'] = 'Each line is "order amount from | fee", both numbers.';
            }
        } elseif ($entity === 'floor_section') {
            $this->floorRules($data, $e, $errors, $name);
        } elseif ($entity === 'device') {
            $this->deviceRules($data, $e, $errors);
        } elseif ($entity === 'place_setup') {
            $this->placeSetupRules($data, $e, $errors);
        } elseif ($entity === 'item') {
            $pc = (string) ($data['production_place'] ?? '');
            if ($pc === '') {
                $errors['production_place'] = 'Choose where this item is made. Every item needs a production place (use the counter place for things that are not prepared).';
            } elseif (! ConfigEntry::where('entity', 'production_place')->where('code', $pc)->where('is_active', true)->exists()) {
                $errors['production_place'] = 'Choose an existing, active production place.';
            }
        } elseif ($entity === 'production_place') {
            $this->uniqueName('production_place', $name, $e, $errors, 'There is already a production place with that name.');
        } elseif ($entity === 'size_scale') {
            $sizes = \App\Services\ListText::sizes($data['sizes'] ?? '');
            if (! $sizes) {
                $errors['sizes'] = 'Add at least one size.';
            } elseif (count($sizes) > 30) {
                $errors['sizes'] = 'A scale can have at most 30 sizes.';
            } elseif (collect($sizes)->where('default', true)->count() > 1) {
                $errors['sizes'] = 'Only one size can be the default (*).';
            }
            $this->uniqueName('size_scale', $name, $e, $errors, 'There is already a size scale with that name.');
        } elseif ($entity === 'modifier_group') {
            $mode = (string) ($data['production_mode'] ?? '');
            $mp = (string) ($data['production_place'] ?? '');
            if (! in_array($mode, ['with_item', 'own_place'], true)) {
                $errors['production_mode'] = 'Choose where the options are made: with the main item, or at a production place of their own.';
            } elseif ($mode === 'own_place' && ($mp === '' || ! ConfigEntry::where('entity', 'production_place')->where('code', $mp)->where('is_active', true)->exists())) {
                $errors['production_place'] = 'Choose the production place that makes these options.';
            }
            $opts = \App\Services\ListText::options($data['options'] ?? '');
            if (! $opts) {
                $errors['options'] = 'Add at least one option.';
            } elseif (count($opts) > 60) {
                $errors['options'] = 'A group can have at most 60 options.';
            }
            foreach (preg_split('/\R/', (string) ($data['options'] ?? '')) as $n => $line) {
                $parts = array_map('trim', explode('|', $line));
                if (trim($line) !== '' && isset($parts[1]) && $parts[1] !== '' && ! is_numeric($parts[1])) {
                    $errors['options'] = 'Line '.($n + 1).': the extra price must be a number.';
                    break;
                }
                // a fourth column names the production place that makes this one option (it overrides the group's setting)
                if (trim($line) !== '' && ($parts[3] ?? '') !== '' && ! ConfigEntry::where('entity', 'production_place')->whereRaw('lower(code) = ?', [mb_strtolower($parts[3])])->where('is_active', true)->exists()) {
                    $errors['options'] = 'Line '.($n + 1).': "'.$parts[3].'" is not an active production place code.';
                    break;
                }
            }
            if (($data['max_select'] ?? null) !== null && $data['max_select'] < ($data['min_select'] ?? 0)) {
                $errors['max_select'] = 'The most cannot be below the least.';
            }
            if (($data['min_select'] ?? 0) > count($opts)) {
                $errors['min_select'] = 'It cannot ask for more choices than there are options.';
            }
            $this->uniqueName('modifier_group', $name, $e, $errors, 'There is already a modifier group with that name.');
        } elseif ($entity === 'item') {
            $nm = mb_strtolower($name);
            if ($nm !== '' && ConfigEntry::where('entity', 'item')->where('is_active', true)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->get()->contains(fn ($i) => mb_strtolower($i->name) === $nm)) {
                $errors['name'] = 'Another item already has that name (the POS needs item names to be unique).';
            }
        } elseif ($entity === 'quick_menu') {
            $this->uniqueName('quick_menu', $name, $e, $errors, 'There is already a quick menu with that name.');
            if (mb_strlen($name) > 30) {
                $errors['name'] = 'The tab label can be at most 30 characters so it fits on the POS.';
            }
            if (count($data['items'] ?? []) > 120) {
                $errors['items'] = 'A quick menu can hold at most 120 items.';
            } elseif (empty($data['items'])) {
                $errors['items'] = 'Choose at least one item.';
            }
        } elseif ($entity === 'upsell') {
            $this->uniqueName('upsell', $name, $e, $errors, 'There is already an upsell rule with that name.');
            if (empty($data['trigger_items']) && empty($data['trigger_categories'])) {
                $errors['trigger_items'] = 'Choose at least one trigger: an item or a category.';
            }
            if (empty($data['suggest_items'])) {
                $errors['suggest_items'] = 'Choose at least one item to suggest.';
            } elseif (count($data['suggest_items']) > 6) {
                $errors['suggest_items'] = 'Suggest at most 6 items so the waiter can choose at a glance.';
            }
            if (array_intersect((array) ($data['suggest_items'] ?? []), (array) ($data['trigger_items'] ?? []))) {
                $errors['suggest_items'] = 'An item cannot be both a trigger and a suggestion of the same rule.';
            }
        } elseif ($entity === 'quick_payment') {
            $active = ConfigEntry::where('entity', 'quick_payment')->where('is_active', true)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->count();
            if ($active >= 6) {
                $errors['name'] = 'The till shows at most 6 quick payment buttons. Retire one first.';
            }
            if (mb_strlen($name) > 24) {
                $errors['name'] = 'The button label can be at most 24 characters so it fits on the POS.';
            }
        } elseif ($entity === 'theme') {
            $mine = array_values(array_filter(array_map('intval', (array) request()->input('site_ids', $e?->site_ids ?? []))));
            $clash = ConfigEntry::where('entity', 'theme')->where('is_active', true)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->get()
                ->first(fn ($c) => empty($c->site_ids) ? ! $mine : ($mine && array_intersect($c->site_ids, $mine)));
            if ($clash) {
                $errors['preset'] = $clash->name.' is already the active theme for these sites. Keep one active theme per site.';
            }
            // Text that cannot be read on its background is refused.
            $bg = $data['background'] ?? null;
            $tx = $data['text'] ?? null;
            if ($bg && $tx && self::contrast($bg, $tx) < 3.0) {
                $errors['text'] = 'That text colour is too close to the background colour to read. Pick colours that contrast more.';
            }
        } elseif ($entity === 'house_account') {
            if (($data['kind'] ?? null) === 'staff') {
                $emp = mb_strtolower(trim((string) ($data['employee'] ?? '')));
                if ($emp === '') {
                    $errors['employee'] = 'Name the employee this account belongs to.';
                } elseif (ConfigEntry::where('entity', 'house_account')->where('is_active', true)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->get()
                    ->contains(fn ($c) => ($c->data['kind'] ?? null) === 'staff' && mb_strtolower(trim((string) ($c->data['employee'] ?? ''))) === $emp)) {
                    $errors['employee'] = 'That employee already has a staff account.';
                }
            }
        } elseif (in_array($entity, ['kitchen_setting', 'service_setting', 'till_setting'], true)) {
            $mine = array_values(array_filter(array_map('intval', (array) request()->input('site_ids', $e?->site_ids ?? []))));
            $clash = ConfigEntry::where('entity', $entity)->where('is_active', true)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->get()
                ->first(fn ($c) => empty($c->site_ids) || ! $mine || array_intersect($c->site_ids, $mine));
            if ($clash) {
                $errors[match ($entity) { 'kitchen_setting' => 'serve_mode', 'till_setting' => 'multiple_tills', default => 'use_courses' }] = $clash->name.' already sets the '.match ($entity) { 'kitchen_setting' => 'kitchen', 'till_setting' => 'till', default => 'service' }.' rules for these sites. Keep one active rule set per site.';
            }
        } elseif ($entity === 'price_category') {
            if (! empty($data['price_list']) && ! ConfigEntry::where('entity', 'price_list')->where('code', $data['price_list'])->where('is_active', true)->exists()) {
                $errors['price_list'] = 'There is no active price list with that code.';
            }
        } elseif ($entity === 'order_type') {
            if (! empty($data['price_category']) && ! ConfigEntry::where('entity', 'price_category')->where('code', $data['price_category'])->where('is_active', true)->exists()) {
                $errors['price_category'] = 'There is no active price category with that code.';
            }
        } elseif ($entity === 'price_list') {
            $days = array_filter(array_map('trim', explode(',', (string) ($data['days'] ?? ''))), fn ($d) => $d !== '');
            foreach ($days as $d) {
                if (! preg_match('/^[1-7]$/', $d)) {
                    $errors['days'] = 'Days are numbers 1 (Monday) to 7 (Sunday), separated by commas.';
                    break;
                }
            }
            foreach (['starts_at', 'ends_at'] as $k) {
                if (($data[$k] ?? null) && ! preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', (string) $data[$k])) {
                    $errors[$k] = 'Use a 24-hour time like 17:30.';
                }
            }
            if ((bool) ($data['starts_at'] ?? null) !== (bool) ($data['ends_at'] ?? null)) {
                $errors['ends_at'] = 'Give both a from and a to time, or neither.';
            }
            if (($data['is_default'] ?? false)) {
                $other = ConfigEntry::where('entity', 'price_list')->where('is_active', true)->when($e, fn ($q) => $q->where('id', '!=', $e->id))->get()
                    ->first(fn ($c) => ($c->data['is_default'] ?? false) && (empty($c->site_ids) || empty($e?->site_ids) || array_intersect($c->site_ids, $e->site_ids ?? [])));
                if ($other) {
                    $errors['is_default'] = $other->name.' is already the default list. Switch it off there first.';
                }
            }
        } elseif ($entity === 'service_fee') {
            $types = array_filter(array_map('trim', explode(',', (string) ($data['order_types'] ?? ''))));
            $allowed = array_keys(config('entities.order_type.fields.pos_type.options'));
            if ($types && array_diff($types, $allowed)) {
                $errors['order_types'] = 'Use these order types: '.implode(', ', $allowed).'.';
            }
            if (($data['mode'] ?? null) === 'percent' && ($data['value'] ?? 0) > 100) {
                $errors['value'] = 'A percentage cannot exceed 100.';
            }
            foreach (array_filter(array_map('trim', explode(',', (string) ($data['alternates'] ?? '')))) as $a) {
                if (! is_numeric($a) || $a < 0 || $a > 100) {
                    $errors['alternates'] = 'Alternate rates are percentages between 0 and 100.';
                }
            }
        }
    }

    /** WCAG contrast ratio of two #rrggbb colours. */
    public static function contrast(string $a, string $b): float
    {
        $lum = function (string $h): float {
            $c = array_map(fn ($x) => hexdec($x) / 255, str_split(ltrim($h, '#'), 2));
            $c = array_map(fn ($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);

            return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        };
        [$x, $y] = [$lum($a), $lum($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    private function date(mixed $v, array &$errors, string $field): ?Carbon
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $v, 'UTC');
        } catch (\Throwable) {
            $errors[$field] = 'That date is not valid.';

            return null;
        }
    }
}
