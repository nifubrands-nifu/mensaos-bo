<?php

use App\Models\PosRoleTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** Forcing a clock-out is now its own right. Designations that could force one before (they held "force a clock-out and add an attendance") keep it. */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('pos_role_templates')) {
            return;
        }
        foreach (PosRoleTemplate::all() as $t) {
            $has = (array) $t->permissions;
            if (in_array('ATTENDANCE_FORCE', $has, true) && ! in_array('ATTENDANCE_FORCE_OUT', $has, true)) {
                $merged = array_values(array_unique(array_merge($has, ['ATTENDANCE_FORCE_OUT'])));
                sort($merged);
                $t->forceFill(['permissions' => $merged])->save();
            }
        }
    }

    public function down(): void {}
};
