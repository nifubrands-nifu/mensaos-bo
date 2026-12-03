<?php

namespace App\Http\Controllers\Concerns;

use App\Support\ApiError;
use Illuminate\Validation\ValidationException;

/** Turn a rule failure into a message on the form instead of an error page. */
trait GuardsForm
{
    private function guard(callable $fn)
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }
    }
}
