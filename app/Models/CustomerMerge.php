<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerMerge extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'merged_at' => 'datetime', 'undone_at' => 'datetime'];
    }
}
