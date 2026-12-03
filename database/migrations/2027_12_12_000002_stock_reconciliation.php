<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The variance case of a stock count: what is missing, how much the tolerance allows, and the excess that has to end in a disposition.
        Schema::create('stock_reconciliations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_count_id')->unique()->constrained('stock_counts')->cascadeOnDelete();
            $t->foreignId('storage_id')->nullable()->constrained('storages')->nullOnDelete();
            $t->unsignedBigInteger('period_id')->nullable();           // the custody period this count closes
            $t->unsignedBigInteger('rule_id')->nullable();             // the tolerance rule applied
            $t->bigInteger('shortage_cents')->default(0);              // the cost of what is missing
            $t->bigInteger('surplus_cents')->default(0);
            $t->bigInteger('allowed_cents')->default(0);               // within tolerance
            $t->bigInteger('excess_cents')->default(0);                // beyond it: needs dispositions
            $t->string('band', 6)->default('green');                   // green (within), amber (review), red (investigate)
            $t->string('note', 250)->nullable();
            $t->foreignId('allowed_journal_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::table('staff_charges', function (Blueprint $t) {
            $t->unsignedBigInteger('stock_reconciliation_id')->nullable()->after('reconciliation_id');
            $t->unsignedBigInteger('disposition_id')->nullable()->after('stock_reconciliation_id');
        });
    }

    public function down(): void
    {
        Schema::table('staff_charges', fn (Blueprint $t) => $t->dropColumn(['stock_reconciliation_id', 'disposition_id']));
        Schema::dropIfExists('stock_reconciliations');
    }
};
