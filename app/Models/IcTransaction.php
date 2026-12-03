<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IcTransaction extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['tx_date' => 'date:Y-m-d', 'settled_on' => 'date:Y-m-d'];
    }
}
