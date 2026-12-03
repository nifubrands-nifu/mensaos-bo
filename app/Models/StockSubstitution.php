<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockSubstitution extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['original_qty' => 'float', 'substitute_qty' => 'float'];
    }
}
