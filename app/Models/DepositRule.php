<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DepositRule extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['weekdays' => 'array', 'is_active' => 'boolean', 'date_from' => 'date:Y-m-d', 'date_to' => 'date:Y-m-d'];
    }
}
