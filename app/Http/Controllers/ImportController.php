<?php

namespace App\Http\Controllers;

use App\Models\ConfigEntry;
use App\Models\Supplier;
use App\Services\Imports\ImportHub;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Administration > Imports: a card per master data import, a CSV template, a preview that writes nothing, then Apply. */
class ImportController extends Controller
{
    public function __construct(private readonly ImportHub $hub) {}

    public function index(Request $r)
    {
        $u = $r->user();

        return view('imports.index', ['types' => collect(ImportHub::TYPES)->filter(fn ($t) => $u->allows($t['perm'])), 'result' => null, 'type' => null, 'opts' => [], 'token' => null] + $this->lists());
    }

    public function template(Request $r, string $type)
    {
        abort_unless(isset(ImportHub::TYPES[$type]) && $r->user()->allows(ImportHub::TYPES[$type]['perm']), 404);

        return response(ImportHub::template($type), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="import-'.$type.'-template.csv"']);
    }

    public function run(Request $r, string $type)
    {
        abort_unless(isset(ImportHub::TYPES[$type]), 404);
        $apply = (bool) $r->input('apply');
        $opts = $r->only(['update', 'supplier_id', 'name', 'effective_from', 'price_list']);
        try {
            if ($apply) {
                $token = (string) $r->input('token');
                abort_unless(preg_match('/^[a-f0-9-]{36}$/', $token) && Storage::disk('local')->exists("imports/$token.csv"), 422);
                $csv = Storage::disk('local')->get("imports/$token.csv");
            } else {
                $r->validate(['file' => ['nullable', 'file', 'max:'.(ImportHub::MAX_BYTES / 1024)], 'csv' => ['nullable', 'string']]);
                $csv = $r->hasFile('file') ? (string) file_get_contents($r->file('file')->getRealPath()) : (string) $r->input('csv');
                if (trim($csv) === '') {
                    throw ValidationException::withMessages(['file' => 'Choose a CSV file, or paste its contents.']);
                }
                $token = (string) Str::uuid();
            }
            $res = $this->hub->run($r->user(), $type, $csv, $opts, $apply);
            if ($apply) {
                Storage::disk('local')->delete("imports/$token.csv");
                $token = null;
            } else {
                Storage::disk('local')->put("imports/$token.csv", $csv);
            }
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['import' => $e->getMessage()]);
        }

        return view('imports.index', ['types' => collect(ImportHub::TYPES)->filter(fn ($t) => $r->user()->allows($t['perm'])), 'result' => $res + ['applied' => $apply], 'type' => $type, 'opts' => $opts, 'token' => $token] + $this->lists());
    }

    private function lists(): array
    {
        return ['suppliers' => Supplier::orderBy('name')->get(['id', 'name']), 'priceLists' => ConfigEntry::where('entity', 'price_list')->orderBy('name')->get(['code', 'name'])];
    }
}
