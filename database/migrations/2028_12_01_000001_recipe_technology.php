<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipe_versions', function (Blueprint $t) {
            Schema::hasColumn('recipe_versions', 'usage_norm') || $t->decimal('usage_norm', 12, 3)->nullable();      // gross weight/quantity put into one portion
            Schema::hasColumn('recipe_versions', 'output_norm') || $t->decimal('output_norm', 12, 3)->nullable();    // finished weight/quantity of one portion
            Schema::hasColumn('recipe_versions', 'writeoff_method') || $t->string('writeoff_method', 12)->default('ingredients');   // ingredients | ready
            Schema::hasColumn('recipe_versions', 'instructions') || $t->text('instructions')->nullable();
            Schema::hasColumn('recipe_versions', 'organoleptic') || $t->text('organoleptic')->nullable();            // appearance, taste, smell
            Schema::hasColumn('recipe_versions', 'serving') || $t->text('serving')->nullable();
            Schema::hasColumn('recipe_versions', 'cook_minutes') || $t->unsignedSmallInteger('cook_minutes')->nullable();
            Schema::hasColumn('recipe_versions', 'cook_minutes_peak') || $t->unsignedSmallInteger('cook_minutes_peak')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recipe_versions', fn (Blueprint $t) => $t->dropColumn(['usage_norm', 'output_norm', 'writeoff_method', 'instructions', 'organoleptic', 'serving', 'cook_minutes', 'cook_minutes_peak']));
    }
};
