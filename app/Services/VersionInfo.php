<?php

namespace App\Services;

use App\Models\Setting;

/**
 * What the MensaOS Admin portal last said the newest versions are (kept by `update:check`), and how a given version compares:
 *   current | update_available | update_due (older than the oldest supported, before the deadline) | update_required (past it) | unknown.
 * Back Office hands its tills the answer for their own POS version on every heartbeat, so a till learns about an update from the Back Office
 * it already talks to. Nothing here ever blocks selling.
 */
class VersionInfo
{
    public const STATES = ['current', 'update_available', 'update_due', 'update_required', 'unknown'];

    /** @param array<string, mixed> $versions the portal's `versions` answer */
    public static function store(array $versions): void
    {
        $clean = [];
        foreach (['backoffice', 'pos'] as $app) {
            $v = (array) ($versions[$app] ?? []);
            $clean[$app] = ['latest' => self::ver($v['latest'] ?? null), 'notes' => isset($v['notes']) ? mb_substr((string) $v['notes'], 0, 500) : null, 'min_supported' => self::ver($v['min_supported'] ?? null),
                'required_by' => $v['required_by'] ?? null, 'published_at' => $v['published_at'] ?? null];
        }
        Setting::put('versions', $clean + ['checked_at' => now()->toIso8601String()]);
    }

    private static function ver(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[0-9A-Za-z.+-]{1,30}$/', $v) ? $v : null;
    }

    /** @return array{state: string, current: ?string, latest: ?string, notes: ?string, min_supported: ?string, required_by: ?string}|null null when the portal has never answered */
    public static function compare(string $app, ?string $current): ?array
    {
        $all = Setting::get('versions');
        $v = is_array($all) ? ($all[$app] ?? null) : null;
        if (! is_array($v)) {
            return null;
        }
        $current = self::ver($current);
        $state = 'unknown';
        if ($current && $v['latest']) {
            $state = version_compare($current, $v['latest'], '<') ? 'update_available' : 'current';
            if ($v['min_supported'] && version_compare($current, $v['min_supported'], '<')) {
                $state = (! $v['required_by'] || $v['required_by'] <= now()->toDateString()) ? 'update_required' : 'update_due';
            }
        }

        return ['state' => $state, 'current' => $current, 'latest' => $v['latest'], 'notes' => $v['notes'], 'min_supported' => $v['min_supported'], 'required_by' => $v['required_by']];
    }
}
