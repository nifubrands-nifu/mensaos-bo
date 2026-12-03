<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoyaltyAccount extends Model
{
    protected $table = 'loyalty_accounts';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['enrolled_on' => 'date:Y-m-d'];
    }
}
