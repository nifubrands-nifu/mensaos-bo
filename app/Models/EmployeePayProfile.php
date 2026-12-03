<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeePayProfile extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['effective_from' => 'date:Y-m-d', 'overtime_multiplier' => 'float', 'pays_paye' => 'boolean', 'pays_nssf' => 'boolean', 'pays_shif' => 'boolean', 'pays_housing' => 'boolean', 'personal_relief' => 'boolean'];
    }
}
