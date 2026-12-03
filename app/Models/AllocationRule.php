<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AllocationRule extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['source_account_ids' => 'array', 'weights' => 'array', 'is_active' => 'boolean'];
    }
}
