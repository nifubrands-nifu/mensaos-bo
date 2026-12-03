<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A discount on one invoice line (percent or fixed). unit_cost_cents stays the price actually payable per unit; the printed price and discount are kept beside it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('supplier_invoice_lines', 'discount_cents') || Schema::table('supplier_invoice_lines', function (Blueprint $t) {
            $t->string('discount_type', 8)->nullable();
            $t->decimal('discount_value', 12, 4)->nullable();
            $t->unsignedBigInteger('discount_cents')->default(0);
            $t->unsignedBigInteger('gross_unit_cost_cents')->nullable();
            $t->unsignedBigInteger('net_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('supplier_invoice_lines', fn (Blueprint $t) => $t->dropColumn(['discount_type', 'discount_value', 'discount_cents', 'gross_unit_cost_cents', 'net_cents']));
    }
};
