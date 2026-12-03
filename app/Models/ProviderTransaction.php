<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderTransaction extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['authorized_at' => 'datetime', 'settled_on' => 'date:Y-m-d'];
    }
}
