<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80)->unique();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('expenses', function (Blueprint $t) {
            $t->id();
            $t->string('number', 24)->nullable()->unique();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('expense_category_id')->constrained();
            $t->foreignId('claimant_id')->constrained('users');
            $t->string('description', 255);
            $t->date('expense_date');
            $t->unsignedBigInteger('amount_cents');                  // the total paid, tax included
            $t->unsignedBigInteger('tax_cents')->default(0);         // of which tax (for reporting; not validated against any tax rule)
            $t->string('currency', 3);
            $t->string('receipt_ref', 80)->nullable();               // receipt or invoice number
            $t->string('status', 10)->default('draft');              // draft, submitted, approved, rejected, cancelled, paid, voided
            $t->string('status_reason', 255)->nullable();
            $t->foreignId('financial_account_id')->nullable()->constrained();   // set when paid
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('payment_reference', 80)->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->index(['site_id', 'status']);
            $t->index(['claimant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }
};
