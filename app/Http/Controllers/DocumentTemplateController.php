<?php

namespace App\Http\Controllers;

use App\Models\DocumentTemplate;
use App\Models\Site;
use App\Services\Documents\DocumentBuilders;
use App\Services\Documents\DocumentRegistry;
use App\Services\Documents\DocumentRenderer;
use App\Services\Documents\DocumentSamples;
use App\Services\Documents\DocumentService;
use App\Services\Documents\TemplateConfig;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Administration > Document templates: design how every printed document looks. */
class DocumentTemplateController extends Controller
{
    public function __construct(private DocumentService $svc)
    {
    }

    private function guard(callable $fn)
    {
        try {
            return $fn();
        } catch (ApiError $e) {
            return back()->withErrors(['template' => $e->getMessage()])->withInput();
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }
    }

    public function index()
    {
        $counts = DocumentTemplate::query()->selectRaw('doc_type, count(*) as n')->groupBy('doc_type')->pluck('n', 'doc_type');
        $defaults = DocumentTemplate::where('is_default', true)->whereNull('site_id')->pluck('name', 'doc_type');

        return view('documents.index', ['groups' => collect(DocumentRegistry::all())->groupBy('group', true)->all(), 'counts' => $counts, 'defaults' => $defaults, 'business' => DocumentService::business(), 'labels' => DocumentService::BUSINESS_KEYS]);
    }

    public function edit(Request $r, string $type)
    {
        abort_unless(DocumentRegistry::exists($type), 404);
        $this->svc->ensureDefault($r->user(), $type);
        $list = $this->svc->forType($type);
        $tpl = $list->firstWhere('id', $r->integer('t')) ?? $list->first();

        return view('documents.edit', ['type' => $type, 'def' => DocumentRegistry::get($type), 'list' => $list, 'tpl' => $tpl, 'cfg' => TemplateConfig::merged($type, $tpl->config), 'sites' => Site::orderBy('name')->get(),
            'hasRecord' => DocumentBuilders::latestId($type) !== null]);
    }

    public function create(Request $r, string $type)
    {
        return $this->guard(function () use ($r, $type) {
            $t = $this->svc->create($r->user(), $type, (string) $r->input('name'), $r->integer('site_id') ?: null, $r->integer('copy_from') ?: null);

            return redirect()->route('doctpl.edit', ['type' => $type, 't' => $t->id])->with('ok', 'Template created.');
        });
    }

    public function update(Request $r, DocumentTemplate $template)
    {
        return $this->guard(function () use ($r, $template) {
            $this->svc->save($r->user(), $template, (string) $r->input('name'), $r->integer('site_id') ?: null, $r->boolean('is_active'), $r->all());

            return redirect()->route('doctpl.edit', ['type' => $template->doc_type, 't' => $template->id])->with('ok', 'Template saved.');
        });
    }

    public function makeDefault(Request $r, DocumentTemplate $template)
    {
        return $this->guard(function () use ($r, $template) {
            $this->svc->makeDefault($r->user(), $template);

            return back()->with('ok', 'This is now the default layout.');
        });
    }

    public function reset(Request $r, DocumentTemplate $template)
    {
        return $this->guard(function () use ($r, $template) {
            $this->svc->reset($r->user(), $template);

            return back()->with('ok', 'Template reset to the standard layout.');
        });
    }

    public function destroy(Request $r, DocumentTemplate $template)
    {
        return $this->guard(function () use ($r, $template) {
            $type = $template->doc_type;
            $this->svc->delete($r->user(), $template);

            return redirect()->route('doctpl.edit', ['type' => $type])->with('ok', 'Template deleted.');
        });
    }

    public function business(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->saveBusiness($r->user(), $r->all());

            return back()->with('ok', 'Business details saved.');
        });
    }

    /** The live preview: the unsaved form settings applied to the newest real record (or made-up data). */
    public function preview(Request $r, string $type)
    {
        abort_unless(DocumentRegistry::exists($type), 404);
        $cfg = TemplateConfig::merged($type, TemplateConfig::clean($type, $r->all()));
        $id = $r->input('sample') || $r->user()->siteIds() !== null ? null : DocumentBuilders::latestId($type);   // real records only for people who see every site
        $doc = $id ? DocumentBuilders::build($type, $id, $r) : DocumentSamples::make($type);

        return response(DocumentRenderer::html($type, $doc, $cfg, $r->user(), []))->header('X-Preview-Source', $id ? 'record' : 'sample');
    }
}
