<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SavedReport extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['params' => 'array', 'columns' => 'array', 'shared' => 'boolean'];
    }
}
