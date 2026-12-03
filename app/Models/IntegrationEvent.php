<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntegrationEvent extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['detail' => 'array', 'retryable' => 'boolean', 'next_attempt_at' => 'datetime'];
    }

    public function integration(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }
}
