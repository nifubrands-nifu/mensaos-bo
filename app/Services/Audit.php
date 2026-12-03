<?php

namespace App\Services;

use App\Models\AuditEntry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** One append-only row per consequential action: who, what, before/after, why. */
class Audit
{
    public static function record(string $action, ?string $entityType = null, string|int|null $entityId = null, ?array $before = null, ?array $after = null, ?string $reason = null, ?int $siteId = null, ?int $actorId = null): AuditEntry
    {
        $req = request();

        return AuditEntry::create([
            'actor_user_id' => $actorId ?? Auth::id(), 'site_id' => $siteId, 'action' => $action, 'entity_type' => $entityType, 'entity_id' => $entityId !== null ? (string) $entityId : null,
            'before_json' => $before, 'after_json' => $after, 'reason' => $reason ? mb_substr($reason, 0, 255) : null,
            'correlation_id' => $req?->attributes->get('correlation_id') ?? tap(Str::lower(Str::random(16)), fn ($id) => $req?->attributes->set('correlation_id', $id)),
            'ip_address' => $req?->ip(),
        ]);
    }
}
