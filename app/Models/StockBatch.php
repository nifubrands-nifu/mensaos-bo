<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockBatch extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['expiry_date' => 'date:Y-m-d', 'received_at' => 'datetime', 'qty_in' => 'float', 'qty_left' => 'float'];
    }
}
