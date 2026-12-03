<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RecipeCostLog extends Model
{
    public const UPDATED_AT = null;
    protected $table = 'recipe_cost_log';

    protected $guarded = [];

    protected function casts(): array
    {
        return [];
    }
}
