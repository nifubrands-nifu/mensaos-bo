<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Terminal extends Model
{
    protected $fillable = ['site_id', 'code', 'last_seen_at', 'active_version', 'app_version', 'pending_events', 'last_pull_at', 'last_push_at', 'last_error', 'ip', 'online_since'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'last_pull_at' => 'datetime', 'last_push_at' => 'datetime', 'online_since' => 'datetime'];
    }

    /** A till that has said nothing for this long counts as offline. Tills report every few seconds while connected. */
    public const ONLINE_WITHIN_SECONDS = 90;

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(self::ONLINE_WITHIN_SECONDS));
    }
}
