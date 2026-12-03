<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A guest who scanned the general QR code gets a tab (name and table number typed in) instead of a table order.
        Schema::table('online_orders', fn (Blueprint $t) => $t->boolean('as_tab')->default(false));
    }

    public function down(): void
    {
        Schema::table('online_orders', fn (Blueprint $t) => $t->dropColumn('as_tab'));
    }
};
