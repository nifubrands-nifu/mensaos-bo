<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntegrationSecret extends Model
{
    protected $guarded = [];

    /** The ciphertext never leaves the model in arrays or JSON. */
    protected $hidden = ['ciphertext'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'retired_at' => 'datetime'];
    }
}
