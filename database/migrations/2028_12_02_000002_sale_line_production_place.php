<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Stock is taken from the store of the production place that made the line, so the line and the store both carry the place. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('sale_lines', 'production_place') || Schema::table('sale_lines', fn (Blueprint $t) => $t->string('production_place', 40)->nullable());
        Schema::hasColumn('storages', 'production_places') || Schema::table('storages', fn (Blueprint $t) => $t->string('production_places', 500)->nullable());
        // A bar-kind store serves the bar-type places; the other revenue stores keep an empty list (every place nobody else claims).
        \Illuminate\Support\Facades\DB::table('storages')->where('purpose', 'revenue')->where('kind', 'bar')->whereNull('production_places')->update(['production_places' => 'type:bar']);
    }

    public function down(): void
    {
        Schema::hasColumn('sale_lines', 'production_place') && Schema::table('sale_lines', fn (Blueprint $t) => $t->dropColumn('production_place'));
        Schema::hasColumn('storages', 'production_places') && Schema::table('storages', fn (Blueprint $t) => $t->dropColumn('production_places'));
    }
};
