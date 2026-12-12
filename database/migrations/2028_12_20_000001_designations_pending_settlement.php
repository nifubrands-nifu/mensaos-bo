<?php

use App\Models\PosRoleTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** The cashier's new "Pending settlement" button (bills a waiter collected M-Pesa for): add it to every role whose menu already lists the cashier's Tabs button. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pos_role_templates') || ! Schema::hasColumn('pos_role_templates', 'pos_menu')) {
            return;
        }
        foreach (PosRoleTemplate::whereNotNull('pos_menu')->get() as $t) {
            $menu = is_array($t->pos_menu) ? $t->pos_menu : (array) json_decode((string) $t->pos_menu, true);
            if (in_array('cash.tabs', $menu, true) && ! in_array('cash.pending_settlement', $menu, true)) {
                $t->forceFill(['pos_menu' => json_encode(array_values(array_merge($menu, ['cash.pending_settlement'])))])->save();
            }
        }
    }

    public function down(): void {}
};
