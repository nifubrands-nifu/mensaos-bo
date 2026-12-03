<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ControlAlert extends Model
{
    protected $table = 'control_alerts';
    protected $guarded = [];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'detected_at' => 'datetime'];
    }
}
