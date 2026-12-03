<?php

namespace App\Services;

use App\Models\ConfigPackage;
use App\Models\Setting;
use App\Models\User;
use App\Support\Canonical;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Back Office changes reach the tills by themselves: as soon as anything that goes to the tills changes, a new package version is
 * built and made live, with no prepare / approve / publish steps. Several changes made in one request become one version.
 *
 * Safety: a configuration that does not pass the usual checks (for example, an item pointing at a retired place) is NOT sent; the tills
 * keep what they have, and the reason is shown on the Packages page and on the dashboard. Switch the setting off (Settings) to go back
 * to preparing, approving and publishing by hand. Rollback still works and is recorded as before.
 */
class AutoPublisher
{
    private static bool $queued = false;

    public static function enabled(): bool
    {
        return (bool) (Setting::get('auto_publish') ?? true);
    }

    /** Called whenever something that goes to the tills changes. The publish happens once, after the request's own work is done. */
    public static function touch(): void
    {
        if (self::$queued || ! self::enabled()) {
            return;
        }
        self::$queued = true;
        app()->terminating(function () {
            self::$queued = false;
            try {
                app(self::class)->run();
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /** Cheap safety net for changes that do not pass through touch() (recipes, logos…): a till asking for its configuration checks at most every 10 seconds. */
    public static function maybe(): void
    {
        if (self::enabled() && Cache::add('autopublish.check', 1, 10)) {
            try {
                app(self::class)->run();
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public function run(?User $by = null): ?ConfigPackage
    {
        if (! self::enabled()) {
            return null;
        }
        $lock = Cache::lock('autopublish.run', 30);
        if (! $lock->get()) {
            return null;   // another request is already doing it, and builds from the latest data
        }
        try {
            if (\App\Services\LicenseGate::blocks('config')) {
                return null;
            }
            $packages = app(PackageService::class);
            $entities = $packages->snapshot();
            $live = ConfigPackage::latestPublished(true);
            $sum = Canonical::checksum($entities);
            if ($live && $live->checksum === $sum) {
                Setting::put('auto_publish_status', ['ok' => true, 'at' => now()->toIso8601String(), 'version' => $live->version, 'problems' => []]);

                return null;
            }
            $problems = $packages->problems($entities);
            if ($problems) {
                Setting::put('auto_publish_status', ['ok' => false, 'at' => now()->toIso8601String(), 'version' => $live?->version, 'problems' => $problems]);

                return null;
            }
            $actor = $by?->id ?? auth()->id() ?? User::where('role', 'owner')->value('id') ?? User::min('id');

            return DB::transaction(function () use ($entities, $sum, $actor, $live) {
                ConfigPackage::whereIn('status', ['draft', 'approved'])->update(['status' => 'discarded']);   // an older hand-made draft is replaced by the latest data
                ConfigPackage::where('status', 'published')->update(['status' => 'superseded']);
                $pkg = ConfigPackage::create(['version' => (int) ConfigPackage::max('version') + 1, 'status' => 'published', 'notes' => 'Published automatically after a change',
                    'payload' => ['entities' => $entities], 'checksum' => $sum, 'created_by' => $actor, 'approved_by' => $actor, 'approved_at' => now(), 'published_by' => $actor, 'published_at' => now()]);
                Audit::record('package.published', 'package', $pkg->version, ['live' => $live?->version], ['live' => $pkg->version], 'Automatic');
                Setting::put('auto_publish_status', ['ok' => true, 'at' => now()->toIso8601String(), 'version' => $pkg->version, 'problems' => []]);

                return $pkg;
            });
        } finally {
            $lock->release();
        }
    }
}
