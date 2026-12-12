<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where a shift's cash went after it was accepted: into a safe, or banked. Each row is one placement and points at the account entry it made.
        Schema::create('shift_cash_placements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
            $t->foreignId('financial_account_id')->constrained('financial_accounts');
            $t->string('kind', 10);                                   // safe or bank
            $t->unsignedBigInteger('amount_cents');
            $t->string('reference', 80)->nullable();                  // the deposit slip / bank reference
            $t->string('note', 250)->nullable();
            $t->unsignedBigInteger('account_entry_id')->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('reversed_at')->nullable();
            $t->timestamps();
            $t->index('shift_id');
        });
        // Supporting documents (banking slips, vouchers) kept against an account entry. Files live on the private disk.
        Schema::create('account_entry_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_entry_id')->constrained('account_entries')->cascadeOnDelete();
            $t->string('original_name', 200);
            $t->string('path', 255);
            $t->string('mime', 60);
            $t->unsignedInteger('size_bytes');
            $t->string('sha256', 64);
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_entry_documents');
        Schema::dropIfExists('shift_cash_placements');
    }
};
