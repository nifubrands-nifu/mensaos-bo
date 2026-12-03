<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventLine extends Model
{
    protected $table = 'event_lines';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['qty' => 'float', 'per_guest' => 'boolean'];
    }
}
