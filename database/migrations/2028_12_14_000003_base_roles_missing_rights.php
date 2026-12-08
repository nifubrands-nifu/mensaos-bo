<?php

use App\Models\PosRoleTemplate;
use App\Services\BaseDesignations;
use App\Services\PosPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The base roles (waiter, cashier, hostess, supervisor) were seeded before the Back Office knew TABLE_ASSIGN, F_CLOR, F_DCO, F_STRN and F_REP, so those
 * rights were silently left out. Add what each base role should hold and lacks, unless someone deliberately forbade it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('pos_role_templates') || ! Schema::hasColumn('pos_role_templates', 'denied')) {
            return;
        }
        $catalog = PosPermissions::allCodes();
        foreach (BaseDesignations::definitions() as $d) {
            $t = PosRoleTemplate::whereRaw('lower(code) = ?', [$d['code']])->first();
            if (! $t || $d['rights'] === null) {
                continue;
            }
            $has = (array) $t->permissions;
            $add = array_values(array_diff(array_intersect($d['rights'], $catalog), $has, (array) $t->denied));
            if ($add) {
                $new = array_values(array_unique(array_merge($has, $add)));
                sort($new);
                $t->forceFill(['permissions' => $new])->save();
            }
        }
    }

    public function down(): void {}
};
