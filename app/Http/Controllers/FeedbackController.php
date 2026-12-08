<?php

namespace App\Http\Controllers;

use App\Models\FeedbackForm;
use App\Models\FeedbackResponse;
use App\Models\Site;
use App\Services\Audit;
use App\Services\FeedbackService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** CRM > Guest feedback: forms, QR codes and links, the inbox and the numbers behind it. */
class FeedbackController extends Controller
{
    public function __construct(private readonly FeedbackService $svc) {}

    private function siteIds(Request $r)
    {
        return Site::visibleTo($r->user())->pluck('id');
    }

    private function scoped(Request $r)
    {
        $ids = $this->siteIds($r);

        return FeedbackResponse::with('form', 'site')->where(fn ($q) => $q->whereIn('site_id', $ids)->orWhereNull('site_id'));
    }

    public function index(Request $r)
    {
        $to = $r->query('to') ? Carbon::parse($r->query('to')) : now();
        $from = $r->query('from') ? Carbon::parse($r->query('from')) : now()->subDays(29);
        $site = (int) $r->query('site') ?: null;
        $form = (int) $r->query('form') ?: null;
        $status = (string) $r->query('status', '');
        $max = (int) $r->query('max') ?: null;
        $q = $this->scoped($r)->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])->when($site, fn ($x) => $x->where('site_id', $site))->when($form, fn ($x) => $x->where('form_id', $form))
            ->when(in_array($status, ['new', 'seen', 'resolved'], true), fn ($x) => $x->where('status', $status))->when($max, fn ($x) => $x->where('overall', '<=', $max));

        return view('feedback.index', ['rows' => $q->orderByDesc('id')->paginate(25)->withQueryString(), 'stats' => $this->svc->stats($site, $form, $from, $to), 'forms' => FeedbackForm::orderBy('name')->get(),
            'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'from' => $from, 'to' => $to, 'f' => compact('site', 'form', 'status', 'max')]);
    }

    public function export(Request $r)
    {
        $rows = $this->scoped($r)->orderByDesc('id')->limit(20000)->get();
        $keys = $rows->flatMap(fn ($x) => array_keys((array) $x->ratings))->unique()->values();
        $out = fopen('php://temp', 'w+');
        fputcsv($out, array_merge(['Date', 'Form', 'Outlet', 'Overall', 'Recommend (0-10)'], $keys->all(), ['Comment', 'Name', 'Email', 'Phone', 'May contact', 'Source', 'Status', 'Reply']));
        foreach ($rows as $x) {
            fputcsv($out, array_merge([$x->created_at->toDateTimeString(), $x->form?->name, $x->site?->name, $x->overall, $x->recommend], $keys->map(fn ($k) => $x->ratings[$k] ?? '')->all(), [$x->comment, $x->name, $x->email, $x->phone, $x->may_contact ? 'yes' : 'no', $x->source, $x->status, $x->reply]));
        }
        rewind($out);
        $csv = stream_get_contents($out);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="guest-feedback-'.now()->format('Y-m-d').'.csv"']);
    }

    public function forms()
    {
        return view('feedback.forms', ['forms' => FeedbackForm::withCount('responses')->with('site')->orderBy('name')->get()]);
    }

    public function edit(Request $r, ?FeedbackForm $form = null)
    {
        return view('feedback.form', ['f' => $form, 'sites' => Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get(), 'defaults' => FeedbackForm::DEFAULT_ASPECTS]);
    }

    public function save(Request $r, ?FeedbackForm $form = null)
    {
        $in = $r->validate(['name' => ['required', 'string', 'max:120'], 'site_id' => ['nullable', 'integer'], 'title' => ['nullable', 'string', 'max:140'], 'intro' => ['nullable', 'string', 'max:600'], 'thank_you' => ['nullable', 'string', 'max:600'],
            'aspects' => ['nullable', 'string', 'max:800'], 'color' => ['nullable', 'string', 'max:9'], 'review_url' => ['nullable', 'url', 'max:300'], 'review_from' => ['nullable', 'integer', 'between:1,5']]);
        $in += ['is_active' => $r->boolean('is_active'), 'ask_comment' => $r->boolean('ask_comment'), 'ask_contact' => $r->boolean('ask_contact'), 'ask_recommend' => $r->boolean('ask_recommend')];
        if (! empty($in['site_id'])) {
            abort_unless($this->siteIds($r)->contains((int) $in['site_id']), 403);
        }
        try {
            $saved = $this->svc->saveForm($form, $in);
        } catch (ApiError $e) {
            throw ValidationException::withMessages(['aspects' => $e->getMessage()]);
        }
        Audit::record($form ? 'feedback.form.updated' : 'feedback.form.created', 'feedback_form', $saved->id, null, ['name' => $saved->name], null, $saved->site_id);

        return redirect()->route('fb.share', $saved)->with('ok', 'Saved. Print the QR code or paste the link.');
    }

    public function share(FeedbackForm $form)
    {
        return view('feedback.share', ['f' => $form]);
    }

    public function handle(Request $r, FeedbackResponse $response)
    {
        abort_unless($response->site_id === null || $this->siteIds($r)->contains($response->site_id), 404);
        $in = $r->validate(['status' => ['required', 'in:new,seen,resolved'], 'reply' => ['nullable', 'string', 'max:2000']]);
        $this->svc->handle($r->user(), $response, $in['status'], $in['reply'] ?? null);
        Audit::record('feedback.handled', 'feedback_response', $response->id, null, ['status' => $in['status']], null, $response->site_id);

        return back()->with('ok', 'Saved.');
    }
}
