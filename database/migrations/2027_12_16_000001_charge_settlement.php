<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Staff paying what they owe directly (cash, M-Pesa, bank), without payroll.
        Schema::create('staff_charge_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('staff_charge_id')->constrained('staff_charges')->cascadeOnDelete();
            $t->unsignedBigInteger('amount_cents');
            $t->string('method', 10);                                    // cash | mpesa | bank
            $t->string('reference', 80)->nullable();
            $t->string('status', 10)->default('posted');                 // posted | reversed
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::table('variance_dispositions', function (Blueprint $t) {
            $t->string('paid_method', 10)->nullable();
            $t->string('paid_reference', 80)->nullable();
            $t->timestamp('paid_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('variance_dispositions', function (Blueprint $t) {
            $t->dropColumn(['paid_method', 'paid_reference', 'paid_at']);
        });
        Schema::dropIfExists('staff_charge_payments');
    }
};
