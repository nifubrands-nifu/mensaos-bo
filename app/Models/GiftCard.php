<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GiftCard extends Model
{
    protected $table = 'gift_cards';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_on' => 'date:Y-m-d', 'activated_at' => 'datetime'];
    }
}
