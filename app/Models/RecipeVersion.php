<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RecipeVersion extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['yield_qty' => 'float', 'effective_from' => 'date:Y-m-d'];
    }

    public function lines()
    {
        return $this->hasMany(RecipeLine::class)->orderBy('id');
    }
}
