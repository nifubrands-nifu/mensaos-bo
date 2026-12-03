<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BackupRecord extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['manifest' => 'array', 'verified_at' => 'datetime', 'pruned_at' => 'datetime', 'offsite_ok' => 'boolean', 'verified_ok' => 'boolean'];
    }
}
