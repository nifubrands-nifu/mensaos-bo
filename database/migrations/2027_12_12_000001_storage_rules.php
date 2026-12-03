<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storages', function (Blueprint $t) {
            $t->string('purpose', 8)->default('cost')->after('kind');             // cost: purchases and transfers only, nothing is sold. revenue: sells; stock leaves only by sale, write-off or a return transfer
            $t->string('sale_categories', 500)->nullable()->after('purpose');     // revenue storage: the menu categories (comma separated) whose sales use its stock; blank = all not claimed by another
        });
        Schema::create('storage_requisitions', function (Blueprint $t) {          // a revenue storage asking a cost storage of the same site for stock
            $t->id();
            $t->string('number', 24)->nullable()->unique();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('from_storage_id')->constrained('storages');           // supplies
            $t->foreignId('to_storage_id')->constrained('storages');             // asks
            $t->string('status', 10)->default('requested');                      // requested, approved, issued, rejected, cancelled
            $t->string('note', 255)->nullable();
            $t->string('status_reason', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->unsignedBigInteger('transfer_id')->nullable();
            $t->timestamps();
            $t->index(['site_id', 'status']);
        });
        Schema::create('storage_requisition_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('storage_requisition_id')->constrained('storage_requisitions')->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained();
            $t->decimal('qty_requested', 14, 3);
            $t->decimal('qty_approved', 14, 3)->nullable();
        });
        Schema::table('storage_transfers', function (Blueprint $t) {
            $t->string('type', 8)->default('transfer')->after('status');         // transfer | return
            $t->unsignedBigInteger('returns_transfer_id')->nullable();           // a return answers an earlier transfer
            $t->unsignedBigInteger('requisition_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('storage_transfers', fn (Blueprint $t) => $t->dropColumn(['type', 'returns_transfer_id', 'requisition_id']));
        Schema::dropIfExists('storage_requisition_lines');
        Schema::dropIfExists('storage_requisitions');
        Schema::table('storages', fn (Blueprint $t) => $t->dropColumn(['purpose', 'sale_categories']));
    }
};
