<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EtimsEvent extends Model
{
    protected $table = 'etims_events';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['request' => 'array', 'response' => 'array', 'submitted_at' => 'datetime'];
    }
}
