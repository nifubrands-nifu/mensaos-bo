<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What happens to stock when it is issued to a storage: stays inventory there, or is expensed on issue.
        Schema::create('consumption_policies', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('storage_id')->constrained()->cascadeOnDelete();                       // the storage stock is issued TO
            $t->foreignId('stock_group_id')->nullable()->constrained('stock_groups')->nullOnDelete();   // null = every group
            $t->string('treatment', 10);                                                         // inventory | expense
            $t->foreignId('expense_account_id')->nullable()->constrained('gl_accounts')->nullOnDelete();
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['storage_id', 'is_active']);
        });
        Schema::table('stock_ledger', fn (Blueprint $t) => $t->foreignId('counter_account_id')->nullable()->constrained('gl_accounts')->nullOnDelete());
        Schema::table('storage_transfer_lines', fn (Blueprint $t) => $t->foreignId('expensed_account_id')->nullable()->constrained('gl_accounts')->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('storage_transfer_lines', function (Blueprint $t) {
            $t->dropConstrainedForeignId('expensed_account_id');
        });
        Schema::table('stock_ledger', function (Blueprint $t) {
            $t->dropConstrainedForeignId('counter_account_id');
        });
        Schema::dropIfExists('consumption_policies');
    }
};
