<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Services\TxnDelete;
use Illuminate\Http\Request;

/** One delete endpoint for every transaction list; the rules live in TxnDelete. */
class TxnController extends Controller
{
    use GuardsForm;

    public function destroy(Request $r, string $type, int $id, TxnDelete $svc)
    {
        return $this->guard(function () use ($r, $type, $id, $svc) {
            $msg = $svc->delete($r->user(), $type, $id, $r->filled('reason') ? mb_substr((string) $r->input('reason'), 0, 250) : null);

            return redirect()->route(TxnDelete::listRoute($type))->with('ok', $msg);
        });
    }
}
