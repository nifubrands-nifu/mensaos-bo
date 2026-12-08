<?php

use App\Models\PosRoleTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** Combining tables and reprinting a bill are now rights of their own. Roles that could already move items or take payments keep working: they get the new rights too. */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('pos_role_templates') || ! Schema::hasColumn('pos_role_templates', 'denied')) {
            return;
        }
        foreach (PosRoleTemplate::all() as $t) {
            $has = (array) $t->permissions;
            $denied = (array) $t->denied;
            $add = [];
            in_array('F_OMO', $has, true) && ! in_array('ORDER_MERGE', $has, true) && ! in_array('ORDER_MERGE', $denied, true) && $add[] = 'ORDER_MERGE';
            (in_array('PAYMENT_TAKE', $has, true) || in_array('F_CCB', $has, true)) && ! in_array('BILL_REPRINT', $has, true) && ! in_array('BILL_REPRINT', $denied, true) && $add[] = 'BILL_REPRINT';
            if ($add) {
                $new = array_values(array_unique(array_merge($has, $add)));
                sort($new);
                $t->forceFill(['permissions' => $new])->save();
            }
        }
    }

    public function down(): void {}
};
