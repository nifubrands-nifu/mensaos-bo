<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeePayItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }
}
