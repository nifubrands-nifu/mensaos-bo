<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_price_lists', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->nullable()->unique();                        // SPL-00001
            $t->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $t->string('name', 100);
            $t->date('effective_from');
            $t->date('effective_to')->nullable();                                  // set only by ending an approved list
            $t->string('status', 10)->default('draft');                            // draft, submitted, approved, rejected, cancelled
            $t->string('note', 255)->nullable();
            $t->string('status_reason', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->index(['supplier_id', 'status', 'effective_from']);
        });
        Schema::create('supplier_price_list_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supplier_price_list_id')->constrained('supplier_price_lists')->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $t->string('supplier_code', 60)->nullable();
            $t->unsignedBigInteger('price_cents');                                 // per base unit of the item
            $t->decimal('min_qty', 12, 3)->default(0);
            $t->timestamps();
            $t->unique(['supplier_price_list_id', 'stock_item_id'], 'spl_line_unique');
            $t->index('stock_item_id');
        });
        Schema::create('requisitions', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->nullable()->unique();                        // REQ-00001
            $t->foreignId('requesting_site_id')->constrained('sites')->cascadeOnDelete();
            $t->foreignId('supplying_site_id')->constrained('sites')->cascadeOnDelete();
            $t->string('status', 10)->default('draft');                            // draft, submitted, approved, rejected, fulfilled, cancelled
            $t->date('needed_by')->nullable();
            $t->string('notes', 255)->nullable();
            $t->string('status_reason', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->foreignId('transfer_id')->nullable()->constrained('stock_transfers')->nullOnDelete();
            $t->timestamps();
            $t->index(['requesting_site_id', 'status']);
            $t->index(['supplying_site_id', 'status']);
        });
        Schema::create('requisition_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('requisition_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $t->decimal('qty_requested', 14, 3);
            $t->decimal('qty_approved', 14, 3)->nullable();
            $t->unique(['requisition_id', 'stock_item_id']);
        });
    }

    public function down(): void
    {
        foreach (['requisition_lines', 'requisitions', 'supplier_price_list_lines', 'supplier_price_lists'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
