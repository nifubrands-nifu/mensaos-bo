<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['last_activity_at' => 'datetime', 'erased_at' => 'datetime', 'birthday' => 'date:Y-m-d'];
    }
}
