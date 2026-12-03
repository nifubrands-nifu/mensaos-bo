<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayrollAdjustment extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_taxable' => 'boolean'];
    }
}
