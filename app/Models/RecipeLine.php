<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RecipeLine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['qty' => 'float'];
    }
}
