<?php

namespace App\Http\Controllers;

use App\Support\Modules;
use Illuminate\Http\Request;

/** The module map: every screen in the Modules document, built ones linked, planned ones listed. */
class ModuleController extends Controller
{
    public function index(Request $r)
    {
        $tree = Modules::tree($r->user(), true);
        $count = ['built' => 0, 'planned' => 0];
        foreach ($tree as $m) {
            foreach ($m['groups'] as $g) {
                foreach ($g['items'] as $it) {
                    $count[$it['built'] ? 'built' : 'planned']++;
                }
            }
        }

        return view('modules.index', ['tree' => $tree, 'count' => $count]);
    }
}
