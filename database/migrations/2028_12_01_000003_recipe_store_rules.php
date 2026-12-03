<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "Ingredients by store": per site, an ingredient the recipe does not use there, and/or the write-off method used there.
        Schema::hasTable('recipe_store_rules') || Schema::create('recipe_store_rules', function (Blueprint $t) {
            $t->id();
            $t->string('scope_key', 80)->index();
            $t->foreignId('site_id')->constrained('sites')->cascadeOnDelete();
            $t->unsignedBigInteger('stock_item_id')->nullable();      // null = the row sets the write-off method for the whole recipe at this site
            $t->string('writeoff_method', 12)->nullable();            // ingredients | ready
            $t->timestamps();
            $t->unique(['scope_key', 'site_id', 'stock_item_id'], 'rsr_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_store_rules');
    }
};
