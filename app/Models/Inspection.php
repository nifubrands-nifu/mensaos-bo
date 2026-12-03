<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Inspection extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['results' => 'array', 'passed' => 'boolean', 'inspected_at' => 'datetime'];
    }
}
