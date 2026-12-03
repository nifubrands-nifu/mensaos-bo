<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockGroup extends Model
{
    protected $table = 'stock_groups';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['fixed_price' => 'boolean', 'is_active' => 'boolean', 'markup_pct' => 'float', 'min_qty' => 'float', 'max_qty' => 'float'];
    }
}
