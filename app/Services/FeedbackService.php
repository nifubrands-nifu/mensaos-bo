<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\FeedbackForm;
use App\Models\FeedbackResponse;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Guest feedback: a form per venue (or one for all), an overall star rating, ratings for the things the venue cares about (food, service…),
 * a comment and optional contact details. Answers are linked to the guest's customer record when the email or phone is already known.
 */
class FeedbackService
{
    public function ensureSlug(string $name, ?int $ignore = null): string
    {
        $base = Str::slug($name) ?: 'feedback';
        $slug = $base;
        for ($i = 2; FeedbackForm::where('slug', $slug)->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    /** @param array<string, mixed> $in */
    public function saveForm(?FeedbackForm $f, array $in): FeedbackForm
    {
        $aspects = [];
        foreach (preg_split('/\R/', (string) ($in['aspects'] ?? '')) ?: [] as $line) {
            $label = Str::limit(trim($line), 40, '');
            if ($label === '') {
                continue;
            }
            $key = Str::slug($label, '_') ?: 'a'.count($aspects);
            while (collect($aspects)->contains('key', $key)) {
                $key .= '_';
            }
            $aspects[] = ['key' => $key, 'label' => $label];
        }
        count($aspects) <= 12 || throw new ApiError('Choose at most 12 things to rate.', 'VALIDATION', 422);
        $color = (string) ($in['color'] ?? '');
        $data = ['name' => Str::limit(trim((string) $in['name']), 120, ''), 'site_id' => ! empty($in['site_id']) ? (int) $in['site_id'] : null, 'is_active' => ! empty($in['is_active']),
            'title' => ($in['title'] ?? '') !== '' ? Str::limit((string) $in['title'], 140, '') : null, 'intro' => ($in['intro'] ?? '') !== '' ? Str::limit((string) $in['intro'], 600, '') : null,
            'thank_you' => ($in['thank_you'] ?? '') !== '' ? Str::limit((string) $in['thank_you'], 600, '') : null, 'aspects' => $aspects,
            'ask_comment' => ! empty($in['ask_comment']), 'ask_contact' => ! empty($in['ask_contact']), 'ask_recommend' => ! empty($in['ask_recommend']),
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : null,
            'review_url' => ($in['review_url'] ?? '') !== '' && preg_match('#^https://#i', (string) $in['review_url']) ? Str::limit((string) $in['review_url'], 300, '') : null,
            'review_from' => max(1, min(5, (int) ($in['review_from'] ?? 5)))];
        if ($f) {
            $f->update($data);

            return $f->refresh();
        }

        return FeedbackForm::create($data + ['slug' => $this->ensureSlug($data['name'])]);
    }

    /**
     * A guest's answer. Rate limits and a honeypot sit in front; here the numbers are checked and the guest is matched to a customer record.
     *
     * @param  array<string, mixed>  $in
     */
    public function submit(FeedbackForm $f, array $in, string $ip, string $source = 'link'): FeedbackResponse
    {
        $overall = (int) ($in['overall'] ?? 0);
        ($overall >= 1 && $overall <= 5) || throw new ApiError('Please tap a star rating to say how your visit was.', 'VALIDATION', 422);
        $ratings = [];
        foreach ((array) $f->aspects as $a) {
            $v = (int) data_get($in, 'ratings.'.$a['key'], 0);
            if ($v >= 1 && $v <= 5) {
                $ratings[$a['key']] = $v;
            }
        }
        $recommend = $f->ask_recommend && isset($in['recommend']) && $in['recommend'] !== '' ? max(0, min(10, (int) $in['recommend'])) : null;
        $email = mb_strtolower(trim((string) ($in['email'] ?? '')));
        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiError('That email address does not look right.', 'VALIDATION', 422);
        }
        $phone = trim((string) ($in['phone'] ?? ''));
        if ($phone !== '' && ! preg_match('/^[0-9+()\s-]{7,30}$/', $phone)) {
            throw new ApiError('That phone number does not look right.', 'VALIDATION', 422);
        }
        $hash = substr(hash('sha256', $ip.'|'.config('app.key')), 0, 32);
        if (FeedbackResponse::where('form_id', $f->id)->where('ip_hash', $hash)->where('created_at', '>', now()->subSeconds(45))->exists()) {
            throw new ApiError('Thank you, we already have your answer.', 'DUPLICATE', 429);
        }
        $siteId = $f->site_id ?: (! empty($in['site']) && Site::where('id', (int) $in['site'])->where('is_active', true)->exists() ? (int) $in['site'] : null);
        $mayContact = ! empty($in['may_contact']) && ($email !== '' || $phone !== '');

        return FeedbackResponse::create(['form_id' => $f->id, 'site_id' => $siteId, 'customer_id' => $this->match($email, $phone), 'overall' => $overall, 'recommend' => $recommend, 'ratings' => $ratings,
            'comment' => $f->ask_comment && trim((string) ($in['comment'] ?? '')) !== '' ? Str::limit(trim((string) $in['comment']), 2000, '') : null,
            'name' => Str::limit(trim((string) ($in['name'] ?? '')), 100, '') ?: null, 'email' => $email ?: null, 'phone' => $phone ?: null, 'may_contact' => $mayContact,
            'source' => in_array($source, ['qr', 'link', 'embed', 'order'], true) ? $source : 'link', 'visit_ref' => Str::limit(trim((string) ($in['ref'] ?? '')), 40, '') ?: null, 'ip_hash' => $hash]);
    }

    /** The customer record this email or phone already belongs to, if any. */
    public function match(string $email, string $phone): ?int
    {
        $ne = $email !== '' ? CustomerService::normalize('email', $email) : '';
        $np = strlen(preg_replace('/\D+/', '', $phone)) >= 7 ? CustomerService::normalize('phone', $phone) : '';
        if ($ne === '' && $np === '') {
            return null;
        }
        $ids = CustomerContact::where('is_active', true)->where(function ($w) use ($ne, $np) {
            $ne !== '' && $w->orWhere(fn ($x) => $x->where('kind', 'email')->where('normalized', $ne));
            $np !== '' && $w->orWhere(fn ($x) => $x->where('kind', '!=', 'email')->where('normalized', $np));
        })->pluck('customer_id')->unique();

        return Customer::whereIn('id', $ids)->whereIn('status', ['active', 'inactive'])->orderBy('id')->value('id');
    }

    /** Mark seen, or answer: the reply is kept with who wrote it. */
    public function handle(User $by, FeedbackResponse $r, string $status, ?string $reply): FeedbackResponse
    {
        in_array($status, ['new', 'seen', 'resolved'], true) || throw new ApiError('Unknown status.', 'VALIDATION', 422);
        $r->update(['status' => $status, 'reply' => $reply !== null && trim($reply) !== '' ? Str::limit(trim($reply), 2000, '') : $r->reply, 'handled_by' => $by->id, 'handled_at' => now()]);

        return $r->refresh();
    }

    /**
     * The numbers on the dashboard.
     *
     * @return array<string, mixed>
     */
    public function stats(?int $siteId, ?int $formId, Carbon $from, Carbon $to): array
    {
        $rows = FeedbackResponse::with('form')->when($siteId, fn ($q) => $q->where('site_id', $siteId))->when($formId, fn ($q) => $q->where('form_id', $formId))
            ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])->get();
        $n = $rows->count();
        $aspects = [];
        foreach ($rows as $r) {
            foreach ((array) $r->ratings as $k => $v) {
                $label = collect((array) $r->form?->aspects)->firstWhere('key', $k)['label'] ?? Str::headline($k);
                $aspects[$label][] = $v;
            }
        }
        $aspects = collect($aspects)->map(fn ($v) => ['avg' => round(array_sum($v) / count($v), 2), 'n' => count($v)])->sortByDesc('avg')->all();
        $rec = $rows->whereNotNull('recommend');
        $nps = $rec->count() ? (int) round(($rec->where('recommend', '>=', 9)->count() - $rec->where('recommend', '<=', 6)->count()) * 100 / $rec->count()) : null;
        $weeks = $rows->groupBy(fn ($r) => $r->created_at->copy()->startOfWeek()->toDateString())->sortKeys()->map(fn ($g) => ['n' => $g->count(), 'avg' => round($g->avg('overall'), 2)])->all();
        $stars = [];
        for ($i = 5; $i >= 1; $i--) {
            $stars[$i] = $rows->where('overall', $i)->count();
        }
        $sites = $rows->groupBy('site_id')->map(fn ($g, $id) => ['name' => $id ? (Site::find($id)?->name ?? 'Unknown') : 'Not stated', 'n' => $g->count(), 'avg' => round($g->avg('overall'), 2)])->sortByDesc('avg')->values()->all();

        return ['n' => $n, 'avg' => $n ? round($rows->avg('overall'), 2) : null, 'nps' => $nps, 'aspects' => $aspects, 'weeks' => $weeks, 'stars' => $stars, 'sites' => $sites,
            'open' => $rows->where('status', 'new')->count(), 'low' => $rows->where('overall', '<=', 2)->where('status', '!=', 'resolved')->count()];
    }
}
