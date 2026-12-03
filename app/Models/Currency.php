<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Currency extends Model
{
    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['code', 'name', 'symbol', 'minor_units', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'minor_units' => 'integer'];
    }
}
