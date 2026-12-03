<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_items', function (Blueprint $t) {
            $t->boolean('tracks_batches')->default(false);               // stock of this item is kept in batches with expiry dates, oldest expiry out first
            $t->decimal('temp_max_c', 4, 1)->nullable();                 // warmest acceptable temperature at delivery (chilled 5, frozen -15); blank = not checked
        });
        Schema::table('goods_receipt_lines', function (Blueprint $t) {
            $t->string('batch_no', 40)->nullable();
            $t->date('expiry_date')->nullable();
            $t->decimal('temperature_c', 4, 1)->nullable();
            $t->string('temp_note', 250)->nullable();                    // why a warm delivery was accepted
        });
        Schema::create('stock_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('storage_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained();
            $t->string('batch_no', 40);
            $t->date('expiry_date')->nullable();                         // none sorts last: it goes out after everything that expires
            $t->timestamp('received_at')->useCurrent();
            $t->decimal('qty_in', 14, 3);
            $t->decimal('qty_left', 14, 3);
            $t->unsignedBigInteger('unit_cost_cents')->nullable();
            $t->foreignId('goods_receipt_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('temperature_c', 4, 1)->nullable();
            $t->string('status', 12)->default('ok');                     // ok | quarantined (not issued until released)
            $t->string('note', 250)->nullable();
            $t->timestamps();
            $t->index(['storage_id', 'stock_item_id', 'expiry_date']);
            $t->index(['site_id', 'expiry_date']);
        });
        Schema::create('batch_allocations', function (Blueprint $t) {   // which batches a stock movement took stock from
            $t->id();
            $t->foreignId('stock_ledger_id')->constrained('stock_ledger')->cascadeOnDelete();
            $t->foreignId('stock_batch_id')->constrained('stock_batches')->cascadeOnDelete();
            $t->decimal('qty', 14, 3);                                  // positive: the amount taken out of the batch
            $t->boolean('carried')->default(false);                     // a transfer has already moved this to the receiving storage
            $t->timestamps();
            $t->index('stock_ledger_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('batch_allocations');
        Schema::dropIfExists('stock_batches');
        Schema::table('goods_receipt_lines', function (Blueprint $t) {
            $t->dropColumn(['batch_no', 'expiry_date', 'temperature_c', 'temp_note']);
        });
        Schema::table('stock_items', function (Blueprint $t) {
            $t->dropColumn(['tracks_batches', 'temp_max_c']);
        });
    }
};
