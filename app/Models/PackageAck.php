<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PackageAck extends Model
{
    protected $fillable = ['package_id', 'site_id', 'terminal_code', 'result', 'error', 'applied_at'];

    protected function casts(): array
    {
        return ['applied_at' => 'datetime'];
    }
}
