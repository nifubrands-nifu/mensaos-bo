<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Head Chef and Chef POS role templates: the kitchen rights come from here, not from a setting on the till. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pos_role_templates')) {
            return;
        }
        $chef = ['KITCHEN_VIEW', 'KITCHEN_COOK', 'SHELF_COOK', 'SHELF_WRITEOFF'];
        $head = array_merge($chef, ['KDS_MANAGE', 'KDS_INVENTORY', 'KDS_REPORTS', 'KITCHEN_DISPATCH', 'SHELF_REPORT', 'ATTENDANCE_VIEW']);
        foreach ([['head_chef', 'Head Chef', $head], ['chef', 'Chef', $chef]] as [$code, $name, $perms]) {
            DB::table('pos_role_templates')->where('code', $code)->exists() || DB::table('pos_role_templates')->insert(['code' => $code, 'name' => $name, 'pos_role' => 'server', 'permissions' => json_encode($perms), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Templates may already be in use: left in place.
    }
};
