<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BudgetScenario extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['adjustments' => 'array'];
    }
}
