<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A cutting plan: one item in, and what it is expected to give (per unit in), with how the cost is split.
        Schema::create('disassembly_templates', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->foreignId('stock_item_id')->constrained('stock_items');          // the item that is cut
            $t->string('basis', 10)->default('weight');                          // weight | value | share
            $t->string('note', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('disassembly_template_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('disassembly_template_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 10);                                              // main | byproduct | waste
            $t->foreignId('stock_item_id')->nullable()->constrained('stock_items');   // none for waste
            $t->string('label', 80)->nullable();                                 // names a waste line
            $t->decimal('expected_per_unit', 14, 4);                             // expected quantity for each 1 unit cut
            $t->decimal('share_pct', 7, 3)->nullable();                          // for basis share
            $t->unsignedBigInteger('market_value_cents')->nullable();            // per unit, for basis value
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disassembly_template_lines');
        Schema::dropIfExists('disassembly_templates');
    }
};
