<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_lines', function (Blueprint $t) {
            $t->foreignId('storage_id')->nullable()->constrained('storages')->nullOnDelete();   // where this line moved stock, when not the document's own storage
            $t->string('kind', 10)->default('main');                                             // main | byproduct (outputs)
            $t->decimal('expected_qty', 14, 3)->nullable();                                      // what the template expected, for yield variance
            $t->unsignedBigInteger('market_value_cents')->nullable();                            // value per unit used to split the cost
        });
        Schema::table('production_orders', function (Blueprint $t) {
            $t->foreignId('template_id')->nullable()->constrained('disassembly_templates')->nullOnDelete();
            $t->decimal('yield_pct', 7, 2)->nullable();                                          // good output as a percentage of what went in
            $t->string('basis', 10)->nullable();                                                 // weight | value | share
        });
        Schema::create('production_waste', function (Blueprint $t) {
            $t->id();
            $t->foreignId('production_order_id')->constrained()->cascadeOnDelete();
            $t->string('label', 80);
            $t->decimal('qty', 14, 3);
            $t->decimal('expected_qty', 14, 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_waste');
        Schema::table('production_orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('template_id');
            $t->dropColumn(['yield_pct', 'basis']);
        });
        Schema::table('production_lines', function (Blueprint $t) {
            $t->dropConstrainedForeignId('storage_id');
            $t->dropColumn(['kind', 'expected_qty', 'market_value_cents']);
        });
    }
};
