<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountPerson extends Model
{
    protected $table = 'account_people';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
