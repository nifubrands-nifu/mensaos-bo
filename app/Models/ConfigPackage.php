<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConfigPackage extends Model
{
    protected $fillable = ['version', 'status', 'notes', 'payload', 'checksum', 'rollback_of', 'created_by', 'approved_by', 'published_by', 'approved_at', 'published_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'approved_at' => 'datetime', 'published_at' => 'datetime'];
    }

    public function acks(): HasMany
    {
        return $this->hasMany(PackageAck::class, 'package_id');
    }

    /** Every column except the (very large) payload. Lists and dashboards never need the payload, and sorting rows that carry it can run MySQL out of sort memory. */
    public function scopeLite($q)
    {
        return $q->select(['id', 'version', 'status', 'notes', 'checksum', 'rollback_of', 'created_by', 'approved_by', 'published_by', 'approved_at', 'published_at', 'created_at', 'updated_at']);
    }

    public static function latestPublished(bool $lite = false): ?self
    {
        return self::when($lite, fn ($q) => $q->lite())->where('status', 'published')->orderByDesc('version')->first();
    }
}
