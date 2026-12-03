<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $t) {
            $t->id();
            $t->string('number', 24)->nullable()->unique();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('status', 16)->default('open');                // open, submitted, approved, cancelled
            $t->string('notes', 255)->nullable();
            $t->string('status_reason', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->index(['site_id', 'status']);
        });
        Schema::create('stock_count_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_count_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained();
            $t->decimal('expected_qty', 14, 3);                       // on hand when the count started
            $t->decimal('counted_qty', 14, 3)->nullable();            // blank = not counted, left alone
        });
        Schema::create('stock_transfers', function (Blueprint $t) {
            $t->id();
            $t->string('number', 24)->nullable()->unique();
            $t->foreignId('from_site_id')->constrained('sites')->cascadeOnDelete();
            $t->foreignId('to_site_id')->constrained('sites')->cascadeOnDelete();
            $t->string('status', 16)->default('draft');              // draft, sent, received, cancelled
            $t->string('notes', 255)->nullable();
            $t->string('status_reason', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['from_site_id', 'status']);
            $t->index(['to_site_id', 'status']);
        });
        Schema::create('stock_transfer_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained();
            $t->decimal('qty', 14, 3);
            $t->decimal('received_qty', 14, 3)->nullable();
        });
    }

    public function down(): void
    {
        foreach (['stock_transfer_lines', 'stock_transfers', 'stock_count_lines', 'stock_counts'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
