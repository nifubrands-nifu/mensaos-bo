<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountingCategory extends Model
{
    protected $table = 'accounting_categories';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_main' => 'boolean', 'is_active' => 'boolean'];
    }
}
