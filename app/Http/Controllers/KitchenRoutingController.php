<?php

namespace App\Http\Controllers;

use App\Models\ConfigEntry;
use App\Services\Audit;
use Illuminate\Http\Request;

/** One page to see and set where each item is made: it decides the KOT printer, the kitchen display station and the stock store. */
class KitchenRoutingController extends Controller
{
    public function index(Request $r)
    {
        $places = ConfigEntry::where('entity', 'production_place')->where('is_active', true)->orderBy('code')->get();
        $q = trim((string) $r->query('q'));
        $only = (string) $r->query('place');
        $items = ConfigEntry::where('entity', 'item')->where('is_active', true)->orderBy('name')->get()
            ->filter(fn ($i) => $q === '' || stripos($i->name.' '.$i->code, $q) !== false)
            ->filter(fn ($i) => $only === '' || ($only === '-' ? empty($i->data['production_place']) : ($i->data['production_place'] ?? '') === $only))
            ->values();
        $counts = ConfigEntry::where('entity', 'item')->where('is_active', true)->get()->groupBy(fn ($i) => $i->data['production_place'] ?? '-')->map->count();

        return view('kitchen.routing', ['places' => $places, 'items' => $items->take(400), 'total' => $items->count(), 'counts' => $counts, 'q' => $q, 'only' => $only]);
    }

    public function save(Request $r)
    {
        $codes = ConfigEntry::where('entity', 'production_place')->where('is_active', true)->pluck('code')->all();
        $set = [];
        foreach ((array) $r->input('place', []) as $code => $to) {
            if ((string) $to !== '') {
                $set[(string) $code] = (string) $to;
            }
        }
        if ($r->filled('bulk_place')) {
            foreach ((array) $r->input('pick', []) as $code) {
                $set[(string) $code] = (string) $r->input('bulk_place');
            }
        }
        foreach ($set as $to) {
            if (! in_array($to, $codes, true)) {
                return back()->withErrors(['form' => 'Choose a production place that exists and is in use.']);
            }
        }
        $n = 0;
        foreach (ConfigEntry::where('entity', 'item')->whereIn('code', array_keys($set))->get() as $e) {
            $to = $set[$e->code];
            if (($e->data['production_place'] ?? null) === $to) {
                continue;
            }
            Audit::record('config.updated', 'item', $e->id, ['production_place' => $e->data['production_place'] ?? null], ['production_place' => $to], 'Kitchen routing');
            $e->update(['data' => array_merge($e->data ?? [], ['production_place' => $to]), 'revision' => $e->revision + 1, 'updated_by' => $r->user()->id]);
            $n++;
        }

        return back()->with('ok', $n === 0 ? 'Nothing changed.' : $n.' item'.($n === 1 ? '' : 's').' moved. Publish a package so the tills and kitchen screens use it.');
    }
}
