<?php

namespace App\Http\Controllers;

use App\Models\ConfigEntry;
use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Tools: the devices and printers of each site, what each till last reported about them, and what prints where. Editing is on the Config pages. */
class ToolsController extends Controller
{
    /** Every till of the visible sites with its light: green when it has reported in the last 90 seconds, red when not. */
    public function status(Request $r)
    {
        $latest = \App\Models\ConfigPackage::latestPublished()?->version;
        $rows = \App\Models\Terminal::whereIn('site_id', Site::visibleTo($r->user())->pluck('id'))->with('site:id,name,code')->orderBy('site_id')->orderBy('code')->get()->map(function ($t) use ($latest) {
            $on = $t->isOnline();
            $ago = fn ($d) => $d ? $d->diffForHumans() : 'never';

            return ['site' => $t->site?->name, 'code' => $t->code, 'online' => $on, 'light' => $on ? 'green' : 'red',
                'headline' => $on ? 'Online since '.($t->online_since ?? $t->last_seen_at)->timezone(config('app.timezone'))->format('H:i') : 'Offline since '.($t->last_seen_at ? $t->last_seen_at->timezone(config('app.timezone'))->format('D j M H:i') : 'it was set up (never connected)'),
                'details' => array_filter([
                    'Last contact' => $ago($t->last_seen_at), 'Address' => $t->ip, 'App version' => $t->app_version,
                    'Settings version' => $t->active_version ? ($t->active_version.($latest && $t->active_version < $latest ? ' (latest is '.$latest.', it is catching up)' : ' (up to date)')) : null,
                    'Sales waiting to send' => $t->pending_events, 'Last download' => $t->last_pull_at ? $ago($t->last_pull_at) : null, 'Last upload' => $t->last_push_at ? $ago($t->last_push_at) : null,
                    'Last problem' => $t->last_error,
                ], fn ($v) => $v !== null && $v !== '')];
        });

        return response()->json(['ok' => true, 'online' => $rows->where('online', true)->count(), 'offline' => $rows->where('online', false)->count(), 'tills' => $rows->values()]);
    }

    public function devices(Request $r)
    {
        $sites = Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get();
        $devices = ConfigEntry::where('entity', 'device')->orderBy('name')->get();
        $setups = ConfigEntry::where('entity', 'place_setup')->where('is_active', true)->orderBy('name')->get();
        $names = $devices->pluck('name', 'code');
        $places = ConfigEntry::where('entity', 'production_place')->pluck('name', 'code');
        $states = DB::table('device_states')->get()->keyBy(fn ($s) => $s->site_id.':'.$s->code);
        $per = [];
        $depl = app(\App\Services\SaleDepletionService::class);
        $activePlaces = ConfigEntry::where('entity', 'production_place')->where('is_active', true)->get();
        foreach ($sites as $s) {
            $mine = fn ($e) => ! $e->site_ids || in_array($s->id, array_map('intval', $e->site_ids), true);
            $per[] = [
                'site' => $s,
                'devices' => $devices->filter($mine)->map(fn ($d) => ['e' => $d, 'state' => $states[$s->id.':'.$d->code] ?? null])->values(),
                'setups' => $setups->filter($mine)->values(),
                // production places sold at this site whose sales would take no stock, because no store serves them
                'uncovered' => $activePlaces->filter($mine)->filter(fn ($p) => ! $depl->storageFor($s->id, $p->code))->pluck('name', 'code'),
            ];
        }

        $notes = \App\Models\AuditEntry::whereIn('action', ['device.till_change_ignored', 'device.merged'])->where('created_at', '>=', now()->subDays(7))->latest('id')->limit(15)->get();

        return view('tools.devices', ['notes' => $notes, 'commands' => DB::table('device_commands')->latest('id')->limit(15)->get(), 'siteNames' => $sites->pluck('name', 'id'), 'per' => $per, 'names' => $names, 'places' => $places, 'can' => $r->user()->allows('config.edit')]);
    }

    /** Ask the site's till to print a test slip (or check the connection) on a device; the answer shows on Tools > Status. */
    public function testPrint(Request $r, string $code)
    {
        abort_unless($r->user()->allows('config.edit'), 403);
        $r->validate(['site_id' => 'required|integer']);
        $site = Site::visibleTo($r->user())->findOrFail((int) $r->input('site_id'));
        $d = ConfigEntry::where('entity', 'device')->where('code', $code)->where('is_active', true)->firstOrFail();
        DB::table('device_commands')->insert(['site_id' => $site->id, 'device_code' => $d->code, 'terminal' => $d->data['terminal'] ?? null, 'command' => 'test', 'status' => 'pending',
            'requested_by' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('ok', 'Test print requested for '.$d->name.'. The till runs it within seconds; the result shows below.');
    }

    /** Queue a test for each of these device codes at a site. @return int how many were queued */
    private function queueTests(Request $r, Site $site, iterable $codes): int
    {
        $n = 0;
        foreach (array_unique(array_filter(is_array($codes) ? $codes : collect($codes)->all())) as $code) {
            $d = ConfigEntry::where('entity', 'device')->where('code', $code)->where('is_active', true)->first();
            if (! $d || ($d->site_ids && ! in_array($site->id, array_map('intval', $d->site_ids), true))) {
                continue;
            }
            DB::table('device_commands')->insert(['site_id' => $site->id, 'device_code' => $d->code, 'terminal' => $d->data['terminal'] ?? null, 'command' => 'test', 'status' => 'pending',
                'requested_by' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            $n++;
        }

        return $n;
    }

    /** Test print every working printer (and drawer) of a site in one go. */
    public function testAll(Request $r)
    {
        abort_unless($r->user()->allows('config.edit'), 403);
        $r->validate(['site_id' => 'required|integer']);
        $site = Site::visibleTo($r->user())->findOrFail((int) $r->input('site_id'));
        $codes = ConfigEntry::where('entity', 'device')->where('is_active', true)->get()->filter(fn ($d) => ($d->data['type'] ?? '') === 'printer')->pluck('code');
        $n = $this->queueTests($r, $site, $codes);

        return back()->with('ok', $n ? "Test print requested on $n printer".($n === 1 ? '' : 's').' at '.$site->name.'. The results show below within seconds.' : 'This site has no active printer to test.');
    }

    /** Test the printers of one production place setup: its printer, the duplicates and the backup, so a wrong route is found before service. */
    public function testSetup(Request $r, string $code)
    {
        abort_unless($r->user()->allows('config.edit'), 403);
        $r->validate(['site_id' => 'required|integer']);
        $site = Site::visibleTo($r->user())->findOrFail((int) $r->input('site_id'));
        $setup = ConfigEntry::where('entity', 'place_setup')->where('code', $code)->where('is_active', true)->firstOrFail();
        $d = $setup->data ?? [];
        $n = $this->queueTests($r, $site, array_merge([$d['printer'] ?? null, $d['backup_printer'] ?? null], (array) ($d['printer_duplicates'] ?? [])));

        return back()->with('ok', $n ? "Test print requested on $n printer".($n === 1 ? '' : 's').' for '.$setup->name.'. The results show on Tools > Devices & printers.' : $setup->name.' has no printer chosen (or it is switched off). Choose one and try again.');
    }
}
