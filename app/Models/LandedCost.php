<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LandedCost extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    public function lines()
    {
        return $this->hasMany(LandedCostLine::class);
    }
}
