<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppDevice extends Model
{
    protected $fillable = ['app', 'name', 'code_hash', 'code_expires_at', 'device_hash', 'registered_at', 'last_seen_at', 'last_ip', 'created_by', 'revoked_at'];

    protected function casts(): array
    {
        return ['code_expires_at' => 'datetime', 'registered_at' => 'datetime', 'last_seen_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function isRegistered(): bool
    {
        return $this->registered_at !== null && $this->revoked_at === null;
    }
}
