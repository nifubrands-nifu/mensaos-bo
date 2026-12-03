<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockLevel extends Model
{
    public $timestamps = false;

    protected $table = 'stock_levels';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['min_qty' => 'float', 'max_qty' => 'float'];
    }
}
