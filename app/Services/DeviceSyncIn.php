<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Devices and printer settings made on a till arrive as events and become configuration here (a device, a production place setup), so the Back Office
 * manages them and the site's other tills get them in the next package. The Back Office keeps the newer of two changes: an event older than the row's
 * last change is ignored. Status reports (online, offline) are only recorded, never published.
 */
class DeviceSyncIn
{
    /** @param array<string, mixed> $p */
    public function apply(Site $site, string $terminal, string $type, array $p, Carbon $at): void
    {
        match ($type) {
            'device.upserted' => $this->upsert($site, $terminal, $p, $at),
            'device.removed' => $this->remove($site, $p, $at),
            'device.status' => $this->status($site, $terminal, $p, $at),
            'route.saved' => $this->route($site, $p, $at),
        };
    }

    /** The code Back Office knows a till's device by: the till's own code, or the code it was matched to when both tills added the same device. */
    private function canon(Site $site, string $code): string
    {
        return DB::table('device_aliases')->where('site_id', $site->id)->where('alias', $code)->value('code') ?? $code;
    }

    /** An existing device at the site that is the same physical device as one a till reports (same serial, same network address, or same name and type). */
    private function twin(Site $site, string $code, string $type, array $data, string $name): ?ConfigEntry
    {
        $rows = ConfigEntry::where('entity', 'device')->where('code', '!=', $code)->get()->filter(fn ($e) => ! $e->site_ids || in_array($site->id, array_map('intval', $e->site_ids), true));

        return $rows->first(function ($e) use ($type, $data, $name) {
            $d = $e->data ?? [];
            if (($d['type'] ?? null) !== $type) {
                return false;
            }
            if (! empty($data['serial']) && ! empty($d['serial'])) {
                return mb_strtolower($data['serial']) === mb_strtolower($d['serial']);
            }
            if (! empty($data['host']) && ($d['host'] ?? null) === $data['host'] && ($d['port'] ?? null) == ($data['port'] ?? null)) {
                return true;
            }

            return empty($data['host']) && empty($d['host']) && mb_strtolower($e->name) === mb_strtolower($name) && ($d['terminal'] ?? null) === ($data['terminal'] ?? null);
        });
    }

    private function code(mixed $c): string
    {
        return mb_substr(strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $c)), 0, 40);
    }

    /** The row for a code at this site (a row for every site counts too). */
    private function find(string $entity, string $code, Site $site): ?ConfigEntry
    {
        return ConfigEntry::where('entity', $entity)->where('code', $code)->get()->first(fn ($e) => ! $e->site_ids || in_array($site->id, array_map('intval', $e->site_ids), true));
    }

    private function upsert(Site $site, string $terminal, array $p, Carbon $at): void
    {
        $code = $this->canon($site, $this->code($p['code']));
        if ($code === '') {
            return;
        }
        $types = ['printer', 'cash_drawer', 'scanner', 'scale', 'display', 'payment_terminal', 'biometric'];
        $type = in_array($p['type'], $types, true) ? $p['type'] : 'printer';
        $s = (array) ($p['settings'] ?? []);
        $data = array_filter([
            'type' => $type, 'driver' => (string) ($p['driver'] ?? 'generic'), 'host' => $p['host'] ?? null, 'port' => isset($p['port']) ? (int) $p['port'] : null, 'serial' => $p['serial'] ?? null,
            'terminal' => ! empty($p['terminal']) ? mb_substr((string) $p['terminal'], 0, 40) : null, 'roles' => array_values(array_filter((array) ($p['roles'] ?? []))),
            'queue' => $s['queue'] ?? null, 'paper_chars' => isset($s['paper_chars']) ? (int) $s['paper_chars'] : null, 'drawer_pin' => isset($s['drawer_pin']) ? (string) $s['drawer_pin'] : null, 'note' => $s['note'] ?? null,
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
        $row = $this->find('device', $code, $site);
        $attrs = ['name' => mb_substr((string) $p['name'], 0, 120), 'data' => $data, 'is_active' => (bool) ($p['enabled'] ?? true)];
        if (! $row && ($twin = $this->twin($site, $code, $type, $data, $attrs['name']))) {
            // the same device was added on another till under another code: keep one device here and remember the till's code for it
            DB::table('device_aliases')->updateOrInsert(['site_id' => $site->id, 'alias' => $this->code($p['code'])], ['code' => $twin->code, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('device.merged', 'device', $twin->code, null, ['till_code' => $this->code($p['code'])], 'Same device added on till '.$terminal.'; kept as one', $site->id);
            $row = $twin;
            $code = $twin->code;
        }
        if ($row && $row->updated_at && $row->updated_at->gt($at)) {
            // changed here more recently than the till says: kept as it is, and said so on Tools > Status
            ($row->data ?? []) == $data && $row->name === $attrs['name'] || Audit::record('device.till_change_ignored', 'device', $code, null, ['till' => $terminal, 'name' => $attrs['name']], 'Till '.$terminal.' sent an older change; Back Office kept its own', $site->id);

            return;
        }
        if ($row) {
            $before = $row->snapshot();
            if (($row->data ?? []) == $data && $row->name === $attrs['name'] && $row->is_active === $attrs['is_active']) {
                return;   // the till is only repeating what is already here: no new package
            }
            $row->update($attrs + ['revision' => $row->revision + 1]);
            Audit::record('device.synced', 'device', $code, $before, $row->snapshot(), 'From till '.$terminal, $site->id);
        } else {
            $row = ConfigEntry::create($attrs + ['entity' => 'device', 'code' => $code, 'site_ids' => [$site->id], 'revision' => 1]);
            Audit::record('device.synced', 'device', $code, null, $row->snapshot(), 'Added on till '.$terminal, $site->id);
        }
    }

    private function remove(Site $site, array $p, Carbon $at): void
    {
        $code = $this->canon($site, $this->code($p['code']));
        $row = $this->find('device', $code, $site);
        if (! $row || ! $row->is_active) {
            return;
        }
        $row->update(['is_active' => false, 'revision' => $row->revision + 1]);
        // A setup must not point at a device that is gone, or the package would be held back.
        foreach (ConfigEntry::where('entity', 'place_setup')->where('is_active', true)->get() as $ps) {
            $d = $ps->data ?? [];
            $new = $d;
            ($d['printer'] ?? null) === $code && $new['printer'] = null;
            ($d['backup_printer'] ?? null) === $code && $new['backup_printer'] = null;
            $new['printer_duplicates'] = array_values(array_diff((array) ($d['printer_duplicates'] ?? []), [$code]));
            $new == $d || $ps->update(['data' => $new, 'revision' => $ps->revision + 1]);
        }
        Audit::record('device.removed_on_till', 'device', $code, null, null, 'Removed on a till', $site->id);
    }

    private function status(Site $site, string $terminal, array $p, Carbon $at): void
    {
        $code = $this->canon($site, $this->code($p['code']));
        $status = in_array($p['status'], ['unknown', 'online', 'offline', 'error'], true) ? $p['status'] : 'unknown';
        $row = DB::table('device_states')->where('site_id', $site->id)->where('code', $code)->first();
        if ($row && $row->reported_at && Carbon::parse($row->reported_at)->gt($at)) {
            return;
        }
        DB::table('device_states')->updateOrInsert(['site_id' => $site->id, 'code' => $code], ['terminal' => mb_substr($terminal, 0, 40), 'status' => $status, 'message' => isset($p['message']) ? mb_substr((string) $p['message'], 0, 250) : null, 'reported_at' => $at, 'updated_at' => now(), 'created_at' => $row->created_at ?? now()]);
    }

    /** A routing set on a till: which printers print a production place's tickets (or the default kitchen, or receipts). */
    private function route(Site $site, array $p, Carbon $at): void
    {
        $target = in_array($p['target'], ['place', 'kitchen', 'receipt'], true) ? $p['target'] : null;
        $place = $target === 'place' ? $this->code($p['place'] ?? '') : '';
        if (! $target || ($target === 'place' && ($place === '' || ! ConfigEntry::where('entity', 'production_place')->where('code', $place)->where('is_active', true)->exists()))) {
            return;
        }
        $live = fn ($c) => $c && ($d = $this->find('device', $this->canon($site, $this->code($c)), $site)) && $d->is_active ? $d->code : null;
        $printer = $live($p['printer'] ?? null);
        $backup = $live($p['backup'] ?? null);
        $dups = array_values(array_filter(array_map($live, (array) ($p['duplicates'] ?? []))));
        $code = mb_substr('PPS-'.$site->id.'-'.($target === 'place' ? $place : strtoupper($target)), 0, 40);
        $row = ConfigEntry::where('entity', 'place_setup')->where('code', $code)->first();
        if ($row && $row->updated_at && $row->updated_at->gt($at)) {
            Audit::record('device.till_change_ignored', 'place_setup', $code, null, ['till' => $p['terminal'] ?? null], 'A till sent an older printer routing; Back Office kept its own', $site->id);

            return;
        }
        $data = array_filter(['target' => $target, 'place' => $place ?: null, 'storage' => $row->data['storage'] ?? null, 'printer' => $printer, 'printer_duplicates' => $dups, 'backup_printer' => $backup], fn ($v) => $v !== null && $v !== '' && $v !== []);
        $name = $target === 'place' ? 'Place '.$place.' at '.$site->code : ($target === 'kitchen' ? 'Default kitchen printer at '.$site->code : 'Receipt printer at '.$site->code);
        if ($row) {
            if (($row->data ?? []) == $data && $row->is_active) {
                return;
            }
            $row->update(['data' => $data, 'is_active' => true, 'revision' => $row->revision + 1]);
        } elseif ($printer || $dups || $backup) {
            ConfigEntry::create(['entity' => 'place_setup', 'code' => $code, 'name' => $name, 'data' => $data, 'site_ids' => [$site->id], 'is_active' => true, 'revision' => 1]);
        }
    }
}
