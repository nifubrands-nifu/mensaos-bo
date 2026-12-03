<?php

namespace App\Services;

use App\Models\Site;
use App\Models\Storage;

/**
 * The storages every site starts with: a main store that receives purchases and production (a cost centre), and a kitchen and a bar that sales deduct
 * from (revenue centres). Places of type Bar go to the bar; every other place goes to the kitchen. Added only when the site has no revenue storage yet, so a site that
 * was set up by hand is left alone. Never fails the creation of a site.
 */
class SiteStorages
{
    /** The bar serves the places of type Bar; the kitchen (no list) serves every other place. */
    public const BAR_PLACES = 'type:bar';

    public static function ensure(Site $site): void
    {
        try {
            if (! Storage::where('site_id', $site->id)->where('is_default', true)->exists()) {
                Storage::create(['site_id' => $site->id, 'code' => 'MAIN', 'name' => 'Main store', 'kind' => 'store', 'purpose' => 'cost', 'is_default' => true, 'is_active' => true]);
            }
            if (Storage::where('site_id', $site->id)->where('purpose', 'revenue')->exists()) {
                return;
            }
            Storage::firstOrCreate(['site_id' => $site->id, 'code' => 'KIT'], ['name' => 'Kitchen', 'kind' => 'kitchen', 'purpose' => 'revenue', 'is_default' => false, 'is_active' => true]);
            Storage::firstOrCreate(['site_id' => $site->id, 'code' => 'BAR'], ['name' => 'Bar', 'kind' => 'bar', 'purpose' => 'revenue', 'production_places' => self::BAR_PLACES, 'is_default' => false, 'is_active' => true]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
