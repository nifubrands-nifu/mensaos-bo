<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoliveSignoff extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime'];
    }
}
