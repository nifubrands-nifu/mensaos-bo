<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayComponent extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_taxable' => 'boolean', 'is_active' => 'boolean'];
    }
}
