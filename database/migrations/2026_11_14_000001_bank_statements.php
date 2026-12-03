<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('financial_account_id')->constrained();
            $t->string('file_name', 190)->nullable();
            $t->unsignedInteger('rows_imported')->default(0);
            $t->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('bank_statement_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bank_statement_id')->constrained()->cascadeOnDelete();
            $t->foreignId('financial_account_id')->constrained();
            $t->string('line_key', 60);                                  // hash of date, reference, amount, text + the nth identical line in the file: re-importing is safe
            $t->date('posted_on');
            $t->string('description', 255)->nullable();
            $t->string('reference', 80)->nullable();
            $t->bigInteger('amount_cents');                              // signed: money in is positive
            $t->bigInteger('balance_cents')->nullable();                 // as stated by the bank
            $t->string('status', 10)->default('unmatched');             // unmatched, matched, created, ignored
            $t->unsignedBigInteger('account_entry_id')->nullable()->unique();   // an entry can answer only one statement line
            $t->string('note', 255)->nullable();
            $t->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('resolved_at')->nullable();
            $t->unique(['financial_account_id', 'line_key']);
            $t->index(['financial_account_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statements');
    }
};
