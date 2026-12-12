<?php

namespace App\Http\Controllers;

use App\Models\ConfigEntry;
use App\Services\ConfigService;
use App\Support\ApiError;
use Illuminate\Http\Request;

/** One place to see and set up VAT, levies and service charge, with the reports used against KRA returns. */
class TaxSetupController extends Controller
{
    public function __construct(private readonly ConfigService $config) {}

    public function index()
    {
        $rows = fn (string $e) => ConfigEntry::where('entity', $e)->orderByDesc('is_active')->orderBy('code')->get();

        return view('taxes.setup', ['taxes' => $rows('tax'), 'fees' => $rows('service_fee')]);
    }

    /** A starting point: Kenya VAT 16% with prices including tax. The accountant confirms the rate and the code. */
    public function preset(Request $r)
    {
        if (ConfigEntry::where('entity', 'tax')->where('code', 'VAT')->exists()) {
            return back()->withErrors(['form' => 'A tax with the code VAT already exists. Edit it instead.']);
        }
        try {
            $this->config->save($r->user(), 'tax', null, ['code' => 'VAT', 'name' => 'VAT 16%', 'rate' => 16, 'kind' => 'tax', 'inclusive' => 1, 'jurisdiction' => 'Kenya', 'reporting_code' => 'A']);
        } catch (ApiError $e) {
            return back()->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('taxes.setup')->with('ok', 'VAT 16% added, prices include it. Confirm the rate and reporting code with your accountant, then publish so the tills use it.');
    }
}
