<?php

use App\Models\PosRoleTemplate;
use App\Services\PosPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * "See My till figures" and "Print an X report" are new rights. Without this, only a role that was created after them would hold them, and a manager or
 * supervisor set up earlier would suddenly be unable to see their own till. Give them to the roles that already carry the sensitive cash rights
 * (a refund, a void, or the manager and owner roles that hold everything), unless someone forbade them. A cashier role keeps neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('pos_role_templates') || ! Schema::hasColumn('pos_role_templates', 'denied')) {
            return;
        }
        $new = ['TILL_SUMMARY_VIEW', 'X_REPORT_PRINT'];
        foreach (PosRoleTemplate::all() as $t) {
            $has = (array) $t->permissions;
            $everything = in_array($t->code, ['manager', 'owner'], true) || $t->pos_role === 'manager';
            if (! $everything && ! array_intersect($has, ['REFUND', 'ORDER_VOID'])) {
                continue;
            }
            $add = array_values(array_diff($new, $has, (array) $t->denied));
            if ($add) {
                $merged = array_values(array_unique(array_merge($has, $add)));
                sort($merged);
                $t->forceFill(['permissions' => $merged])->save();
            }
        }
    }

    public function down(): void {}
};
