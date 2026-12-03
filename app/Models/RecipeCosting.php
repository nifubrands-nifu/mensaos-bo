<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RecipeCosting extends Model
{
    protected $table = 'recipe_costing';

    protected $guarded = [];

    protected function casts(): array
    {
        return [];
    }
}
