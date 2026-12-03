<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccessReviewItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'decided_at' => 'datetime'];
    }

    public function review()
    {
        return $this->belongsTo(AccessReview::class, 'access_review_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
