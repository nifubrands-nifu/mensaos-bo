<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120)->unique();
            $t->string('contact', 120)->nullable();
            $t->string('email', 160)->nullable();
            $t->string('phone', 40)->nullable();
            $t->unsignedSmallInteger('payment_terms_days')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('stock_items', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name', 120);
            $t->string('unit', 12);                                   // kg, g, l, ml, each, case…
            $t->decimal('reorder_level', 14, 3)->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('purchase_orders', function (Blueprint $t) {
            $t->id();
            $t->string('number', 24)->nullable()->unique();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('supplier_id')->constrained();
            $t->string('status', 20)->default('draft');               // draft, submitted, approved, partially_received, received, closed, cancelled
            $t->date('expected_date')->nullable();
            $t->string('notes', 500)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->string('status_reason', 255)->nullable();
            $t->timestamps();
            $t->index(['site_id', 'status']);
        });
        Schema::create('purchase_order_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained();
            $t->decimal('qty', 14, 3);
            $t->decimal('received_qty', 14, 3)->default(0);
            $t->unsignedBigInteger('unit_cost_cents');                // agreed price, kept even if the supplier changes later
        });
        Schema::create('goods_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('request_key', 64)->unique();                  // a retried submit returns this receipt instead of receiving twice
            $t->string('reference', 80)->nullable();                  // supplier delivery note / invoice number
            $t->string('notes', 255)->nullable();
            $t->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('goods_receipt_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('goods_receipt_id')->constrained()->cascadeOnDelete();
            $t->foreignId('purchase_order_line_id')->constrained();
            $t->foreignId('stock_item_id')->constrained();
            $t->decimal('qty', 14, 3);
            $t->unsignedBigInteger('unit_cost_cents');
        });
        Schema::create('stock_ledger', function (Blueprint $t) {      // append-only: stock on hand is the sum of this
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained();
            $t->decimal('qty', 14, 3);                                // signed
            $t->unsignedBigInteger('unit_cost_cents')->nullable();
            $t->string('type', 20);                                   // receipt, waste, adjustment
            $t->string('ref_type', 30)->nullable();
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->string('reason', 255)->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['site_id', 'stock_item_id']);
        });
    }

    public function down(): void
    {
        foreach (['stock_ledger', 'goods_receipt_lines', 'goods_receipts', 'purchase_order_lines', 'purchase_orders', 'stock_items', 'suppliers'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
