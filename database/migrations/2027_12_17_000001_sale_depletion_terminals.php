<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which tills a revenue storage deducts for: sales from these terminals take their stock from it (blank = any terminal).
        Schema::table('storages', fn (Blueprint $t) => $t->string('sale_terminals', 500)->nullable());
    }

    public function down(): void
    {
        Schema::table('storages', fn (Blueprint $t) => $t->dropColumn('sale_terminals'));
    }
};
