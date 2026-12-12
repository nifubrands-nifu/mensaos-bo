<?php

use App\Models\PosRoleTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** Waiters in a team now see only their team's orders. Roles that already see everyone's orders (the all-orders right, and the manager and owner roles) keep seeing everyone's. */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('pos_role_templates') || ! Schema::hasColumn('pos_role_templates', 'denied')) {
            return;
        }
        foreach (PosRoleTemplate::all() as $t) {
            $has = (array) $t->permissions;
            $everyone = in_array($t->code, ['manager', 'owner'], true) || $t->pos_role === 'manager' || in_array('F_AOT', $has, true);
            if ($everyone && ! in_array('TEAM_VIEW_ALL', $has, true) && ! in_array('TEAM_VIEW_ALL', (array) $t->denied, true)) {
                $merged = array_values(array_unique(array_merge($has, ['TEAM_VIEW_ALL'])));
                sort($merged);
                $t->forceFill(['permissions' => $merged])->save();
            }
        }
    }

    public function down(): void {}
};
