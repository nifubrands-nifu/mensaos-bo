<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeeUnavailability extends Model
{
    protected $table = 'employee_unavailability';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['on_date' => 'date:Y-m-d'];
    }
}
