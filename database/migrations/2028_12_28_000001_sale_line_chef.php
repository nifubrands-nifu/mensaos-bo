<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who prepared a dish and how long it took, sent by the till with each closed sale, for the front of house summary. Sales from before this update have neither. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_lines', function (Blueprint $t) {
            Schema::hasColumn('sale_lines', 'chef') || $t->string('chef', 100)->nullable();
            Schema::hasColumn('sale_lines', 'prep_seconds') || $t->unsignedInteger('prep_seconds')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sale_lines', function (Blueprint $t) {
            Schema::hasColumn('sale_lines', 'chef') && $t->dropColumn('chef');
            Schema::hasColumn('sale_lines', 'prep_seconds') && $t->dropColumn('prep_seconds');
        });
    }
};
