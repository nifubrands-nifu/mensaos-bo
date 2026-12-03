<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BqPackage extends Model
{
    protected $table = 'bq_packages';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'per_guest' => 'boolean'];
    }
}
