<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserPermission extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['site_ids' => 'array', 'conditions' => 'array', 'expires_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isLive(?\DateTimeInterface $at = null): bool
    {
        return $this->status === 'active' && (! $this->expires_at || $this->expires_at->gt($at ?? now()));
    }
}
