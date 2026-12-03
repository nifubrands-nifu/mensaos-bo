<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PackingUnit extends Model
{
    protected $table = 'packing_units';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['qty_base' => 'float', 'weight_kg' => 'float', 'is_receiving' => 'boolean', 'is_active' => 'boolean'];
    }
}
