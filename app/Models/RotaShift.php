<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A planned working shift on the rota (not a till shift: see Shift). */
class RotaShift extends Model
{
    protected $table = 'rota_shifts';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['work_date' => 'date:Y-m-d'];
    }
}
