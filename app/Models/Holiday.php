<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['on_date' => 'date:Y-m-d'];
    }
}
