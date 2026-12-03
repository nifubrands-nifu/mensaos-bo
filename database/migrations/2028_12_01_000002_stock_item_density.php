<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('stock_items', 'density_kg_l') || Schema::table('stock_items', fn (Blueprint $t) => $t->decimal('density_kg_l', 8, 3)->nullable());
    }

    public function down(): void
    {
        Schema::hasColumn('stock_items', 'density_kg_l') && Schema::table('stock_items', fn (Blueprint $t) => $t->dropColumn('density_kg_l'));
    }
};
