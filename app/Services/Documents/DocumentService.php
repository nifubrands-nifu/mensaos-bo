<?php

namespace App\Services\Documents;

use App\Models\BrandLogo;
use App\Models\DocumentTemplate;
use App\Models\Setting;
use App\Models\User;
use App\Services\Audit;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Looks up, saves and renders document templates. Several templates may exist per type; one is the default (per site, else for all sites). */
class DocumentService
{
    public const BUSINESS_KEYS = ['company_name' => 'Business name', 'company_address' => 'Address', 'company_phone' => 'Phone', 'company_email' => 'Email', 'company_pin' => 'Tax PIN'];

    private function guard(User $by): void
    {
        if (! $by->allows('documents.manage')) {
            throw new ApiError('You may not change document templates.', 'FORBIDDEN', 403);
        }
    }

    private function type(string $type): void
    {
        if (! DocumentRegistry::exists($type)) {
            throw new ApiError('Unknown document type.', 'UNKNOWN_DOCUMENT', 404);
        }
    }

    /** @return array{0: ?DocumentTemplate, 1: array<string, mixed>} the template used (null = built-in layout) and its settings */
    public function resolve(string $type, ?int $siteId = null, ?int $templateId = null): array
    {
        $this->type($type);
        $q = DocumentTemplate::where('doc_type', $type)->where('is_active', true);
        $tpl = null;
        if ($templateId) {
            $tpl = (clone $q)->whereKey($templateId)->first();
        }
        if (! $tpl && $siteId) {
            $tpl = (clone $q)->where('is_default', true)->where('site_id', $siteId)->first();
        }
        $tpl ??= (clone $q)->where('is_default', true)->whereNull('site_id')->first();

        return [$tpl, TemplateConfig::merged($type, $tpl?->config)];
    }

    /** @return \Illuminate\Support\Collection<int, DocumentTemplate> */
    public function forType(string $type)
    {
        $this->type($type);

        return DocumentTemplate::where('doc_type', $type)->orderByDesc('is_default')->orderBy('name')->get();
    }

    public function ensureDefault(User $by, string $type): void
    {
        $this->type($type);
        if (! DocumentTemplate::where('doc_type', $type)->exists()) {
            DocumentTemplate::create(['doc_type' => $type, 'name' => 'Standard', 'is_default' => true, 'config' => TemplateConfig::defaults($type), 'updated_by' => $by->id]);
        }
    }

    public function create(User $by, string $type, string $name, ?int $siteId = null, ?int $copyFrom = null): DocumentTemplate
    {
        $this->guard($by);
        $this->type($type);
        $name = $this->name($type, $name, null);
        $cfg = TemplateConfig::defaults($type);
        if ($copyFrom && ($src = DocumentTemplate::where('doc_type', $type)->find($copyFrom))) {
            $cfg = TemplateConfig::merged($type, $src->config);
        }
        $tpl = DocumentTemplate::create(['doc_type' => $type, 'site_id' => $siteId ?: null, 'name' => $name, 'is_default' => ! DocumentTemplate::where('doc_type', $type)->exists(), 'config' => $cfg, 'updated_by' => $by->id]);
        Audit::record('document_template.created', 'document_template', $tpl->id, null, ['type' => $type, 'name' => $name]);

        return $tpl;
    }

    private function name(string $type, string $name, ?int $ignoreId): string
    {
        $name = mb_substr(trim($name), 0, 80);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Give the template a name.']);
        }
        if (DocumentTemplate::where('doc_type', $type)->where('name', $name)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            throw ValidationException::withMessages(['name' => 'A template with that name already exists for this document.']);
        }

        return $name;
    }

    /** @param array<string, mixed> $input the form fields */
    public function save(User $by, DocumentTemplate $tpl, string $name, ?int $siteId, bool $active, array $input): DocumentTemplate
    {
        $this->guard($by);
        $name = $this->name($tpl->doc_type, $name, $tpl->id);
        $before = ['name' => $tpl->name, 'version' => $tpl->version];
        $cfg = TemplateConfig::clean($tpl->doc_type, $input);
        if ($tpl->is_default && ! $active) {
            throw ValidationException::withMessages(['active' => 'The default template cannot be switched off. Make another template the default first.']);
        }
        $tpl->update(['name' => $name, 'site_id' => $siteId ?: null, 'is_active' => $active, 'config' => $cfg, 'version' => $tpl->version + 1, 'updated_by' => $by->id]);
        Audit::record('document_template.updated', 'document_template', $tpl->id, $before, ['name' => $name, 'version' => $tpl->version, 'type' => $tpl->doc_type]);

        return $tpl;
    }

    public function makeDefault(User $by, DocumentTemplate $tpl): void
    {
        $this->guard($by);
        DB::transaction(function () use ($tpl) {
            DocumentTemplate::where('doc_type', $tpl->doc_type)->where('site_id', $tpl->site_id)->update(['is_default' => false]);
            $tpl->update(['is_default' => true, 'is_active' => true]);
        });
        Audit::record('document_template.default', 'document_template', $tpl->id, null, ['type' => $tpl->doc_type, 'site_id' => $tpl->site_id]);
    }

    public function delete(User $by, DocumentTemplate $tpl): void
    {
        $this->guard($by);
        if ($tpl->is_default && ! $tpl->site_id && DocumentTemplate::where('doc_type', $tpl->doc_type)->count() > 1) {
            throw new ApiError('Make another template the default before deleting this one.', 'DEFAULT_TEMPLATE', 422);
        }
        Audit::record('document_template.deleted', 'document_template', $tpl->id, ['name' => $tpl->name, 'type' => $tpl->doc_type], null);
        $tpl->delete();
    }

    public function reset(User $by, DocumentTemplate $tpl): void
    {
        $this->guard($by);
        $tpl->update(['config' => TemplateConfig::defaults($tpl->doc_type), 'version' => $tpl->version + 1, 'updated_by' => $by->id]);
        Audit::record('document_template.reset', 'document_template', $tpl->id, null, ['type' => $tpl->doc_type]);
    }

    /** @param array<string, mixed> $in */
    public function saveBusiness(User $by, array $in): void
    {
        $this->guard($by);
        $before = $after = [];
        foreach (self::BUSINESS_KEYS as $k => $label) {
            $v = mb_substr(trim(str_replace("\r", '', (string) ($in[$k] ?? ''))), 0, $k === 'company_address' ? 300 : 120);
            $before[$k] = Setting::get($k);
            $after[$k] = $v;
            Setting::put($k, $v);
        }
        Audit::record('document_template.business', 'settings', 'business_details', $before, $after);
    }

    /** @return array<string, string> */
    public static function business(): array
    {
        $b = [];
        foreach (self::BUSINESS_KEYS as $k => $label) {
            $b[$k] = (string) (Setting::get($k) ?? '');
        }
        $b['company_name'] = $b['company_name'] !== '' ? $b['company_name'] : (string) config('app.name');

        return $b;
    }

    public static function logoUri(): ?string
    {
        $l = null;
        try {
            $l = BrandLogo::find('bo');
        } catch (\Throwable) {
        }

        return $l ? $l->dataUri() : null;
    }
}
