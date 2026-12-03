<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Append-only: the application can write rows but never change or remove them. */
class AuditEntry extends Model
{
    protected $table = 'audit_log';

    public const UPDATED_AT = null;

    protected $fillable = ['actor_user_id', 'site_id', 'action', 'entity_type', 'entity_id', 'before_json', 'after_json', 'reason', 'correlation_id', 'ip_address'];

    protected function casts(): array
    {
        return ['before_json' => 'array', 'after_json' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The audit log is append-only.'));
        static::deleting(fn () => throw new LogicException('The audit log is append-only.'));
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
