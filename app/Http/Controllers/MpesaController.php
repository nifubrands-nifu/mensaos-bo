<?php

namespace App\Http\Controllers;

use App\Models\MpesaTransaction;
use App\Models\Site;
use App\Services\MpesaService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MpesaController extends Controller
{
    public function __construct(private readonly MpesaService $svc) {}

    private function rows(Request $r)
    {
        $q = MpesaTransaction::with('site')->orderByDesc('trans_time')->orderByDesc('id');
        foreach (['kind', 'status'] as $f) {
            if ($r->filled($f)) {
                $q->where($f, $r->input($f));
            }
        }
        if ($r->filled('from')) {
            $q->where('trans_time', '>=', $r->date('from')->startOfDay());
        }
        if ($r->filled('to')) {
            $q->where('trans_time', '<=', $r->date('to')->endOfDay());
        }
        if ($r->filled('q')) {
            $s = mb_strtoupper(trim((string) $r->input('q')));
            $q->where(fn ($w) => $w->where('trans_id', 'like', "%$s%")->orWhere('bill_ref', 'like', '%'.MpesaService::normRef($s).'%')->orWhere('order_ref', 'like', "%$s%"));
        }

        return $q;
    }

    public function index(Request $r)
    {
        $all = (clone $this->rows($r))->get();
        $ok = $all->whereIn('status', ['received', 'claimed']);

        return view('mpesa.index', ['rows' => $this->rows($r)->limit(300)->get(), 'settings' => $this->svc->settings(), 'urls' => $this->svc->urls(), 'canManage' => $r->user()->allows('finance.manage'),
            'totals' => ['in' => (int) $ok->sum('amount_cents'), 'count' => $ok->count(), 'unclaimed' => (int) $all->where('status', 'received')->where('kind', 'c2b')->sum('amount_cents'), 'unclaimed_count' => $all->where('status', 'received')->where('kind', 'c2b')->count(), 'failed' => $all->where('status', 'failed')->count()]]);
    }

    public function export(Request $r)
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['Time (UTC)', 'Kind', 'Receipt', 'Amount', 'Account ref', 'Phone', 'Name', 'Status', 'Site', 'Bill', 'Note']);
        foreach ($this->rows($r)->limit(5000)->get() as $t) {
            fputcsv($out, [$t->trans_time?->format('Y-m-d H:i:s'), strtoupper($t->kind), $t->trans_id, number_format($t->amount_cents / 100, 2, '.', ''), $t->bill_ref, $t->phone_masked, $t->payer, $t->status, $t->site?->code, $t->order_ref, $t->failure]);
        }
        rewind($out);

        return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="mpesa-transactions.csv"']);
    }

    public function save(Request $r)
    {
        $in = $r->validate(['shortcode' => ['nullable', 'string', 'max:20'], 'environment' => ['required', 'in:sandbox,live'], 'consumer_key' => ['nullable', 'string', 'max:200'], 'consumer_secret' => ['nullable', 'string', 'max:200'], 'passkey' => ['nullable', 'string', 'max:300'],
            'merchant_name' => ['nullable', 'string', 'max:26'], 'qr_type' => ['nullable', 'in:BG,PB']]);
        try {
            $this->svc->save($r->user(), $in + ['enabled' => $r->boolean('enabled'), 'qr_enabled' => $r->boolean('qr_enabled')]);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return back()->with('ok', 'Saved.');
    }

    public function register(Request $r)
    {
        try {
            $res = $this->svc->registerUrls($r->user());
        } catch (ApiError $e) {
            return back()->withErrors(['form' => $e->getMessage()]);
        }

        return back()->with($res['ok'] ? 'ok' : 'warn', $res['message']);
    }

    public function rotate(Request $r)
    {
        $this->svc->rotateToken($r->user());

        return back()->with('ok', 'New secret made. Register the addresses with Safaricom again, and give the new STK address to the tills (they fetch it by themselves).');
    }
}
