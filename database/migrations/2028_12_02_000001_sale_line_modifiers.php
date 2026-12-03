<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The choices on a sold line (toppings, extras, ingredients taken off), kept so their stock comes out with the sale. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('sale_lines', 'modifiers') || Schema::table('sale_lines', fn (Blueprint $t) => $t->json('modifiers')->nullable());
    }

    public function down(): void
    {
        Schema::hasColumn('sale_lines', 'modifiers') && Schema::table('sale_lines', fn (Blueprint $t) => $t->dropColumn('modifiers'));
    }
};
