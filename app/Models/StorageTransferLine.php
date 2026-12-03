<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StorageTransferLine extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['qty' => 'float', 'cost_unit_cents' => 'float'];
    }
}
