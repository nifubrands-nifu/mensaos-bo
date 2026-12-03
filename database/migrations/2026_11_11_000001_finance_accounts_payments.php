<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100)->unique();
            $t->string('kind', 10);                                    // cash, bank, petty
            $t->string('currency', 3);
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();   // blank = head office
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('account_entries', function (Blueprint $t) {    // append-only: the balance is the sum; a mistake is reversed, never edited
            $t->id();
            $t->foreignId('financial_account_id')->constrained();
            $t->bigInteger('amount_cents');                            // signed
            $t->string('type', 20);                                    // opening, deposit, withdrawal, transfer_in, transfer_out, supplier_payment, reversal
            $t->string('ref_type', 30)->nullable();
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->string('reference', 80)->nullable();                   // bank reference, slip number…
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('reverses_id')->nullable()->unique();   // an entry can be reversed only once
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['financial_account_id', 'id']);
        });
        Schema::create('payment_batches', function (Blueprint $t) {
            $t->id();
            $t->string('number', 24)->nullable()->unique();
            $t->foreignId('financial_account_id')->constrained();
            $t->string('status', 12)->default('draft');                // draft, approved, paid, cancelled, voided
            $t->string('payment_reference', 80)->nullable();           // set when paid: transfer / cheque / receipt number
            $t->string('status_reason', 255)->nullable();
            $t->unsignedBigInteger('total_cents')->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
        });
        Schema::create('payment_batch_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payment_batch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('supplier_invoice_id')->constrained();
            $t->unsignedBigInteger('amount_cents');                    // the invoice's stated total when the batch was made
        });
        Schema::table('supplier_invoices', function (Blueprint $t) {
            $t->foreignId('payment_batch_id')->nullable()->constrained('payment_batches')->nullOnDelete();   // the live batch an invoice is in (draft to paid)
        });
    }

    public function down(): void
    {
        Schema::table('supplier_invoices', function (Blueprint $t) {
            $t->dropConstrainedForeignId('payment_batch_id');
        });
        foreach (['payment_batch_lines', 'payment_batches', 'account_entries', 'financial_accounts'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
