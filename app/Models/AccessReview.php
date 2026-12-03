<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccessReview extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    public function items()
    {
        return $this->hasMany(AccessReviewItem::class);
    }
}
