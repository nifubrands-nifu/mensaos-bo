<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockBalance extends Model
{
    protected $table = 'stock_balances';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['qty' => 'float', 'avg_cost' => 'float', 'updated_at' => 'datetime'];
    }
}
