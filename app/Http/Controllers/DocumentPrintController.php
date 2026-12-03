<?php

namespace App\Http\Controllers;

use App\Services\Documents\DocumentBuilders;
use App\Services\Documents\DocumentRegistry;
use App\Services\Documents\DocumentRenderer;
use App\Services\Documents\DocumentService;
use Illuminate\Http\Request;

/** One print page for every business document: the record is built into a plain document and laid out by the chosen template. */
class DocumentPrintController extends Controller
{
    public function show(Request $r, string $type, int $id, DocumentService $svc)
    {
        abort_unless(DocumentRegistry::exists($type), 404);
        $def = DocumentRegistry::get($type);
        $u = $r->user();
        abort_unless($u->allows($def['perm']), 403);
        $doc = DocumentBuilders::build($type, $id, $r);
        $mine = $u->siteIds();
        if ($mine !== null) {
            abort_if(! empty($doc['all_sites']), 403, 'Only people who see every site may print this.');
            $sites = array_filter($doc['site_ids'] ?? [$doc['site_id'] ?? null]);
            abort_if($sites && ! array_intersect($sites, $mine), 403);
        }
        [$tpl, $cfg] = $svc->resolve($type, $doc['site_id'] ?? null, $r->integer('template') ?: null);
        $list = \App\Models\DocumentTemplate::where('doc_type', $type)->where('is_active', true)->where(fn ($q) => $q->whereNull('site_id')->when($doc['site_id'] ?? null, fn ($w) => $w->orWhere('site_id', $doc['site_id'])))->orderByDesc('is_default')->orderBy('name')->pluck('name', 'id')->all();

        return response(DocumentRenderer::html($type, $doc, $cfg, $u, ['toolbar' => true, 'templates' => $list, 'current' => $tpl?->id, 'back' => url()->previous() !== $r->fullUrl() ? url()->previous() : null]));
    }
}
