<?php

namespace App\Http\Controllers;

use App\Services\PesapalService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Card payments setup (Pesapal). Seeing it needs finance.view; changing it needs finance.manage. */
class PesapalController extends Controller
{
    public function __construct(private readonly PesapalService $svc) {}

    public function index(Request $r)
    {
        return view('pesapal.index', ['s' => $this->svc->settings(), 'ipn' => $this->svc->ipnUrl(), 'canManage' => $r->user()->allows('finance.manage'), 'ready' => $this->svc->ready()]);
    }

    public function save(Request $r)
    {
        $in = $r->validate(['environment' => ['required', 'in:sandbox,live'], 'consumer_key' => ['nullable', 'string', 'max:200'], 'consumer_secret' => ['nullable', 'string', 'max:200']]);
        try {
            $this->svc->save($r->user(), $in + ['enabled' => $r->boolean('enabled')]);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return back()->with('ok', 'Saved. Register the notification address with Pesapal before taking payments.');
    }

    public function register(Request $r)
    {
        try {
            $res = $this->svc->registerIpn($r->user());
        } catch (ApiError $e) {
            return back()->withErrors(['form' => $e->getMessage()]);
        }

        return back()->with($res['ok'] ? 'ok' : 'warn', $res['message']);
    }
}
