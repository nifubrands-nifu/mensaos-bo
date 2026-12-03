<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SodWaiver extends Model
{
    protected $table = 'sod_waivers';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_on' => 'date:Y-m-d'];
    }
}
