<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Purchase adjustments engine: one-off line discounts on purchase orders, invoice-level adjustments (discounts, self-pickup
 * freight credits, rebates, delivery allowances), the purchase price history, and signed landed costs so a credit can be
 * spread over received stock. Item master and supplier prices are never touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('purchase_order_lines', 'discount_cents') || Schema::table('purchase_order_lines', function (Blueprint $t) {
            $t->unsignedBigInteger('standard_unit_cost_cents')->nullable();   // the price before any one-off discount; unit_cost_cents is what stock is received at
            $t->string('discount_type', 8)->nullable();                       // percent | fixed
            $t->decimal('discount_value', 14, 4)->nullable();
            $t->unsignedBigInteger('discount_cents')->default(0);             // the whole line's discount
        });

        Schema::hasTable('purchase_adjustment_items') || Schema::create('purchase_adjustment_items', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name', 80);
            $t->string('category', 24);                                       // discount | freight_credit | rebate | delivery_allowance | charge
            $t->string('treatment', 10)->default('inventory');                // inventory = spread over the received stock; expense = booked to account_key
            $t->string('account_key', 40)->nullable();                        // chart account key for the expense treatment
            $t->string('tax_treatment', 40)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::hasTable('purchase_adjustments') || Schema::create('purchase_adjustments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supplier_invoice_id')->constrained()->cascadeOnDelete();
            $t->foreignId('purchase_adjustment_item_id')->constrained('purchase_adjustment_items');
            $t->string('description', 255)->nullable();
            $t->bigInteger('amount_cents');                                   // negative = a credit that lowers what is payable
            $t->string('reference', 80)->nullable();
            $t->string('remarks', 255)->nullable();
            $t->string('approval_status', 10)->default('pending');            // pending | approved | rejected
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->string('decision_reason', 255)->nullable();
            $t->timestamp('posted_at')->nullable();                           // spread over the stock (inventory treatment)
            $t->string('dedupe_key', 64)->unique();
            $t->timestamps();
        });

        Schema::hasColumn('supplier_invoices', 'adjustments_total_cents') || Schema::table('supplier_invoices', function (Blueprint $t) {
            $t->bigInteger('adjustments_total_cents')->default(0);
        });

        Schema::hasTable('purchase_price_history') || Schema::create('purchase_price_history', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_item_id')->constrained();
            $t->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('purchase_order_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('goods_receipt_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('qty', 14, 3);
            $t->unsignedBigInteger('standard_cents');                         // unit prices
            $t->unsignedBigInteger('actual_cents');
            $t->unsignedBigInteger('discount_cents')->default(0);             // for the quantity received
            $t->date('transaction_date');
            $t->index(['stock_item_id', 'transaction_date']);
        });

        // A credit spread over received stock is a negative landed cost.
        Schema::table('landed_costs', function (Blueprint $t) {
            $t->bigInteger('amount_cents')->change();
        });
        Schema::table('landed_cost_lines', function (Blueprint $t) {
            $t->bigInteger('delta_cents')->change();
        });

        if (! DB::table('purchase_adjustment_items')->exists()) {
            $now = now();
            foreach ([
                ['ADJ-DISC', 'One-Off Vendor Discount', 'discount', 'inventory', null],
                ['ADJ-PICKUP', 'Self-Pickup Freight Credit', 'freight_credit', 'inventory', null],
                ['ADJ-REBATE', 'Supplier Rebate', 'rebate', 'expense', 'price_variance'],
                ['ADJ-DELIV', 'Delivery Allowance', 'delivery_allowance', 'expense', 'expenses_general'],
            ] as [$code, $name, $cat, $treat, $acct]) {
                DB::table('purchase_adjustment_items')->insert(['code' => $code, 'name' => $name, 'category' => $cat, 'treatment' => $treat, 'account_key' => $acct, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_adjustments');
        Schema::dropIfExists('purchase_adjustment_items');
        Schema::dropIfExists('purchase_price_history');
    }
};
