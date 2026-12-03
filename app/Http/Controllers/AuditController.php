<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use Illuminate\Http\Request;

class AuditController extends Controller
{
    public function index(Request $r)
    {
        $q = AuditEntry::with('actor')->orderByDesc('id');
        foreach (['action', 'entity_type'] as $f) {
            if ($r->filled($f)) {
                $q->where($f, 'like', $r->query($f).'%');
            }
        }

        return view('audit', ['entries' => $q->paginate(60)->withQueryString(), 'f' => $r->query()]);
    }
}
