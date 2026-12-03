<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeeDocument extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['issued_on' => 'date:Y-m-d', 'expires_on' => 'date:Y-m-d', 'retain_until' => 'date:Y-m-d', 'removed_at' => 'datetime'];
    }
}
