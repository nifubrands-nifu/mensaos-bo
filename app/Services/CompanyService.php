<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Companies (legal entities). One ledger holds every company's books; a company's books are the journal lines of the sites it owns. Lines with no site
 * (head office), and sites with no company, belong to the home company. Every site of a company should use the company's currency.
 */
class CompanyService
{
    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    public function save(User $by, ?Company $c, array $in): Company
    {
        if (! $by->allows('accounting.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        $name = trim((string) ($in['name'] ?? ''));
        $cur = strtoupper(trim((string) ($in['currency'] ?? '')));
        if (! preg_match('/^[A-Z0-9-]{2,12}$/', $code) || Company::where('code', $code)->when($c, fn ($q) => $q->where('id', '!=', $c->id))->exists()) {
            $this->fail('code', 'Enter a short unique company code.');
        }
        if ($name === '' || mb_strlen($name) > 120) {
            $this->fail('name', 'Enter the company name.');
        }
        if (! preg_match('/^[A-Z]{3}$/', $cur) || ! \App\Models\Currency::find($cur)) {
            $this->fail('currency', 'Choose a currency that is set up under Currencies.');
        }
        $home = ! empty($in['is_home']);

        return DB::transaction(function () use ($by, $c, $code, $name, $cur, $home) {
            if ($c && $c->currency !== $cur && \App\Models\JournalLine::whereIn('site_id', Site::where('company_id', $c->id)->pluck('id'))->exists()) {
                $this->fail('currency', 'This company already has postings, so its currency cannot change.');
            }
            $first = ! Company::exists();
            $home = $home || $first;
            if ($home) {
                Company::where('is_home', true)->when($c, fn ($q) => $q->where('id', '!=', $c->id))->update(['is_home' => false]);
            }
            $data = ['code' => $code, 'name' => $name, 'currency' => $cur, 'is_home' => $home || ($c?->is_home ?? false)];
            $c = $c ? tap($c)->update($data) : Company::create($data);
            Audit::record('company.save', 'company', $c->id, null, $data);

            return $c;
        });
    }

    /** Give a company its sites. A site belongs to one company; sites left out of every list belong to the home company. */
    public function assignSite(User $by, Site $site, ?Company $c): void
    {
        if (! $by->allows('accounting.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if ($c && strtoupper((string) $site->currency) !== $c->currency) {
            $this->fail('company', $site->name.' trades in '.$site->currency.', but '.$c->name.' keeps its books in '.$c->currency.'.');
        }
        $site->update(['company_id' => $c?->id]);
        Audit::record('company.site', 'site', $site->id, null, ['company' => $c?->code], null, $site->id);
    }

    public static function home(): ?Company
    {
        return Company::where('is_home', true)->first() ?? Company::orderBy('id')->first();
    }

    /** @return list<int> sites whose lines are this company's (for the home company, also sites with no company) */
    public static function siteIds(Company $c): array
    {
        $home = self::home();

        return Site::where(fn ($q) => $q->where('company_id', $c->id)->when($home && $home->id === $c->id, fn ($w) => $w->orWhereNull('company_id')))->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    /** Limit a query on journal lines to one company's books. */
    public static function scope(Builder $q, Company $c, string $col = 'journal_lines.site_id'): Builder
    {
        $ids = self::siteIds($c);
        $home = self::home();

        return $q->where(function ($w) use ($ids, $col, $home, $c) {
            $w->whereIn($col, $ids ?: [0]);
            if ($home && $home->id === $c->id) {
                $w->orWhereNull($col);
            }
        });
    }

    /** The site a company's intercompany entries are posted against. */
    public static function postingSite(Company $c): int
    {
        $id = Site::where('company_id', $c->id)->where('is_active', true)->orderBy('id')->value('id')
            ?? (($h = self::home()) && $h->id === $c->id ? Site::whereNull('company_id')->where('is_active', true)->orderBy('id')->value('id') : null);
        if (! $id) {
            throw new ApiError($c->name.' has no site yet. Give it a site before posting between companies.', 'BAD_STATE', 409);
        }

        return (int) $id;
    }
}
