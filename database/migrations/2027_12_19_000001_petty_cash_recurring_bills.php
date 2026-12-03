<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cash locations: cash, safe, till float, petty cash, mobile money wallet and bank are all financial accounts. A petty cash box also has a float (the amount it is topped back up to).
        Schema::table('financial_accounts', function (Blueprint $t) {
            $t->unsignedBigInteger('float_cents')->default(0);
            $t->foreignId('custodian_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('notes', 255)->nullable();
        });

        // A petty cash voucher: small money paid out of a cash location against an expense category, approved by someone else, with the receipt number kept.
        Schema::create('petty_vouchers', function (Blueprint $t) {
            $t->id();
            $t->string('number', 24)->nullable()->unique();
            $t->foreignId('financial_account_id')->constrained();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('payee', 120);
            $t->foreignId('expense_category_id')->constrained();
            $t->string('description', 255);
            $t->date('voucher_date');
            $t->unsignedBigInteger('amount_cents');
            $t->unsignedBigInteger('tax_cents')->default(0);
            $t->string('currency', 3);
            $t->string('status', 12)->default('draft');            // draft, submitted, approved, paid, rejected, cancelled, voided
            $t->string('receipt_ref', 80)->nullable();
            $t->string('status_reason', 255)->nullable();
            $t->foreignId('requested_by')->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'voucher_date']);
        });

        // Standing payments (rent, internet, water, electricity …). Each one makes a due bill every period, ahead of its due date.
        Schema::create('recurring_payments', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->string('payee', 120);
            $t->foreignId('expense_category_id')->constrained();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('amount_cents')->default(0);    // the usual amount; for a metered bill the estimate
            $t->boolean('is_variable')->default(false);            // the real amount is entered when the bill arrives
            $t->string('currency', 3);
            $t->string('frequency', 10)->default('monthly');       // monthly, quarterly, biannual, yearly
            $t->unsignedTinyInteger('due_day')->default(1);        // 1-31; a short month uses its last day
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->unsignedSmallInteger('lead_days')->default(7);     // the bill is made this many days before it is due
            $t->string('method', 12)->default('bank');             // cash, cheque, bank, mobile, debit_order
            $t->foreignId('financial_account_id')->nullable()->constrained()->nullOnDelete();   // the account it is normally paid from
            $t->string('payee_account', 80)->nullable();           // account number, paybill / till number, meter number
            $t->string('notes', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('recurring_bills', function (Blueprint $t) {
            $t->id();
            $t->string('number', 24)->nullable()->unique();
            $t->foreignId('recurring_payment_id')->constrained()->cascadeOnDelete();
            $t->date('due_date');
            $t->unsignedBigInteger('amount_cents');
            $t->string('currency', 3);
            $t->string('status', 10)->default('due');              // due, paid, cancelled
            $t->string('method', 12)->nullable();                  // how it was really paid
            $t->foreignId('financial_account_id')->nullable()->constrained()->nullOnDelete();
            $t->string('reference', 80)->nullable();               // cheque number, bank or M-Pesa reference
            $t->string('invoice_ref', 80)->nullable();             // the supplier's own invoice or bill number
            $t->string('status_reason', 255)->nullable();
            $t->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $t->date('paid_on')->nullable();
            $t->unsignedBigInteger('entry_id')->nullable();        // the account entry that paid it
            $t->timestamps();
            $t->unique(['recurring_payment_id', 'due_date']);
            $t->index(['status', 'due_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_bills');
        Schema::dropIfExists('recurring_payments');
        Schema::dropIfExists('petty_vouchers');
        Schema::table('financial_accounts', function (Blueprint $t) {
            $t->dropConstrainedForeignId('custodian_id');
            $t->dropColumn(['float_cents', 'notes']);
        });
    }
};
