<?php

namespace App\Http\Controllers;

use App\Services\CatalogImport;
use App\Support\ApiError;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    public function form()
    {
        return view('catalog.import', ['result' => session('result')]);
    }

    public function import(Request $r, CatalogImport $import)
    {
        $json = $r->hasFile('file') ? (string) file_get_contents($r->file('file')->getRealPath()) : (string) $r->input('json');
        $data = json_decode($json, true);
        if (! is_array($data)) {
            return back()->withErrors(['form' => 'That is not valid JSON. Paste the whole file the POS command wrote, or upload it.']);
        }
        try {
            $result = $import->run($r->user(), $data);
        } catch (ApiError $e) {
            return back()->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('catalog.import')->with('result', $result)->with('ok', 'Imported. Review the categories and items, then publish a package to send them to the POS.');
    }
}
