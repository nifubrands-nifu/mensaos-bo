<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreditLimitRequest extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['valid_until' => 'date:Y-m-d', 'decided_at' => 'datetime', 'reverted_at' => 'datetime'];
    }
}
