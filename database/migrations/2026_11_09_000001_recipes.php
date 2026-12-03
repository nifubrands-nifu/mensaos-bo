<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipe_lines', function (Blueprint $t) {
            $t->id();
            $t->string('item_sku', 60)->index();                        // the menu item's code/SKU, as sold on the POS
            $t->string('size', 40)->nullable();                         // blank = every size
            $t->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $t->decimal('qty', 14, 4);                                  // of the stock item, per ONE item sold
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_lines');
    }
};
