<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Budget extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime'];
    }

    public function lines()
    {
        return $this->hasMany(BudgetLine::class);
    }

    public function scenarios()
    {
        return $this->hasMany(BudgetScenario::class);
    }
}
