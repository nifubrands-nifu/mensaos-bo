<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $t) {
            $t->unsignedTinyInteger('payment_weekday')->nullable();          // 1 Monday .. 7 Sunday: pay on the next such day after the delay
            $t->string('price_control', 16)->default('off');                 // off | warn | block_above | block_any (against the agreed price on the supplier's product list)
        });
        Schema::table('stock_ledger', function (Blueprint $t) {
            $t->bigInteger('value_delta_cents')->nullable();                 // type revaluation: value added to (or taken from) the stock on hand, quantity 0
            $t->boolean('provisional')->default(false);                      // stock left with no reliable cost (empty or negative balance); see cost_corrections
        });
        Schema::table('stock_counts', function (Blueprint $t) {
            $t->foreignId('storage_id')->nullable()->constrained('storages')->nullOnDelete();   // null = counted across the whole site on its default storage
        });

        Schema::create('document_sequences', function (Blueprint $t) {
            $t->id();
            $t->string('doc_type', 8);
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('last_no')->default(0);
            $t->unique(['doc_type', 'site_id']);
        });

        Schema::create('landed_costs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('goods_receipt_id')->constrained()->cascadeOnDelete();
            $t->string('label', 80);                                         // freight, duty, handling...
            $t->unsignedBigInteger('amount_cents');
            $t->string('basis', 10);                                         // amount | quantity
            $t->string('status', 8)->default('posted');                      // posted | voided
            $t->string('note', 255)->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('void_reason', 255)->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('landed_cost_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('landed_cost_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained();
            $t->foreignId('storage_id')->constrained('storages');
            $t->unsignedBigInteger('delta_cents');
            $t->boolean('applied')->default(true);                           // false when nothing was on hand to carry the value
        });

        Schema::create('supplier_returns', function (Blueprint $t) {
            $t->id();
            $t->string('number', 32)->unique();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('supplier_id')->constrained();
            $t->foreignId('storage_id')->constrained('storages');
            $t->foreignId('purchase_order_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status', 10)->default('draft');                      // draft | posted | voided | cancelled
            $t->string('reason', 255);
            $t->string('credit_note_no', 60)->nullable();
            $t->unsignedBigInteger('credit_cents')->default(0);              // what the supplier owes back, set when posted
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('posted_at')->nullable();
            $t->string('status_reason', 255)->nullable();
            $t->timestamps();
            $t->index(['supplier_id', 'status']);
        });
        Schema::create('supplier_return_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supplier_return_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained();
            $t->decimal('qty', 14, 3);
            $t->unsignedBigInteger('credit_unit_cents');                     // the price the supplier credits
            $t->decimal('cost_unit_cents', 14, 4)->nullable();               // our stock cost when it left
        });

        Schema::create('write_offs', function (Blueprint $t) {
            $t->id();
            $t->string('number', 32)->unique();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('storage_id')->constrained('storages');
            $t->string('status', 10)->default('draft');                      // draft | posted | voided | cancelled
            $t->string('reason_code', 16);
            $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('value_cents')->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('posted_at')->nullable();
            $t->string('status_reason', 255)->nullable();
            $t->timestamps();
            $t->index(['site_id', 'status']);
        });
        Schema::create('write_off_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('write_off_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained();
            $t->decimal('qty', 14, 3);
            $t->decimal('cost_unit_cents', 14, 4)->nullable();
        });

        Schema::create('storage_transfers', function (Blueprint $t) {
            $t->id();
            $t->string('number', 32)->unique();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('from_storage_id')->constrained('storages');
            $t->foreignId('to_storage_id')->constrained('storages');
            $t->string('status', 8)->default('posted');                      // posted | voided
            $t->string('idem', 80)->nullable()->unique();
            $t->string('note', 255)->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('void_reason', 255)->nullable();
            $t->timestamps();
        });
        Schema::create('storage_transfer_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('storage_transfer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained();
            $t->decimal('qty', 14, 3);
            $t->decimal('cost_unit_cents', 14, 4)->nullable();
        });

        Schema::create('cost_corrections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ledger_id')->unique()->constrained('stock_ledger');   // each provisional movement is corrected once
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('storage_id')->constrained('storages');
            $t->foreignId('stock_item_id')->constrained();
            $t->decimal('qty', 14, 3);                                           // positive quantity that left
            $t->decimal('old_cost_cents', 14, 4);
            $t->decimal('new_cost_cents', 14, 4);
            $t->bigInteger('delta_cents');                                       // (new - old) * qty: extra cost of sales found afterwards
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['cost_corrections', 'storage_transfer_lines', 'storage_transfers', 'write_off_lines', 'write_offs', 'supplier_return_lines', 'supplier_returns', 'landed_cost_lines', 'landed_costs', 'document_sequences'] as $x) {
            Schema::dropIfExists($x);
        }
        Schema::table('stock_counts', fn (Blueprint $t) => $t->dropConstrainedForeignId('storage_id'));
        Schema::table('stock_ledger', fn (Blueprint $t) => $t->dropColumn(['value_delta_cents', 'provisional']));
        Schema::table('suppliers', fn (Blueprint $t) => $t->dropColumn(['payment_weekday', 'price_control']));
    }
};
