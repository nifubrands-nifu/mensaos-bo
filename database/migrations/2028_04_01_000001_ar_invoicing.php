<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ar_recurring', function (Blueprint $t) {
            $t->id();
            $t->foreignId('corporate_account_id')->constrained();
            $t->string('title', 120);
            $t->json('lines');                                          // [{description, qty, unit, tax_pct, account}]
            $t->string('frequency', 10)->default('monthly');           // monthly | quarterly | yearly
            $t->date('next_date');
            $t->date('end_date')->nullable();
            $t->string('status', 10)->default('active');               // active | paused | ended
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('ar_invoices', function (Blueprint $t) {
            $t->id();
            $t->string('number', 24)->nullable()->unique();
            $t->foreignId('corporate_account_id')->constrained();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->date('issue_date');
            $t->date('due_date');
            $t->string('status', 12)->default('draft');                // draft | pending (awaiting credit approval) | issued | rejected | void
            $t->string('reference', 60)->nullable();                   // the customer's PO
            $t->string('notes', 500)->nullable();
            $t->bigInteger('subtotal_cents')->default(0);
            $t->bigInteger('tax_cents')->default(0);
            $t->bigInteger('total_cents')->default(0);
            $t->bigInteger('settled_cents')->default(0);               // paid or credited, from the allocations
            $t->unsignedBigInteger('ledger_id')->nullable();           // the charge on the account ledger
            $t->foreignId('recurring_id')->nullable()->constrained('ar_recurring')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('decision_note', 255)->nullable();
            $t->timestamps();
            $t->unique(['recurring_id', 'issue_date']);
            $t->index(['corporate_account_id', 'status']);
        });
        Schema::create('ar_invoice_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ar_invoice_id')->constrained()->cascadeOnDelete();
            $t->string('description', 200);
            $t->decimal('qty', 12, 3)->default(1);
            $t->bigInteger('unit_cents');
            $t->decimal('tax_pct', 6, 3)->default(0);
            $t->foreignId('gl_account_id')->constrained('gl_accounts');
            $t->bigInteger('net_cents');
            $t->bigInteger('tax_cents');
        });
        Schema::create('ar_credit_notes', function (Blueprint $t) {
            $t->id();
            $t->string('number', 24)->nullable()->unique();
            $t->foreignId('ar_invoice_id')->constrained();
            $t->foreignId('corporate_account_id')->constrained();
            $t->date('issue_date');
            $t->string('reason', 255);
            $t->json('lines');                                          // [{description, net_cents, tax_cents, account}]
            $t->bigInteger('subtotal_cents');
            $t->bigInteger('tax_cents');
            $t->bigInteger('total_cents');
            $t->unsignedBigInteger('ledger_id')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('ar_allocations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ar_invoice_id')->constrained();
            $t->unsignedBigInteger('ledger_id');                       // the payment, credit note or deposit on the account ledger
            $t->bigInteger('amount_cents');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index('ledger_id');
        });
        Schema::create('ar_reminders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ar_invoice_id')->constrained();
            $t->unsignedTinyInteger('stage');
            $t->string('status', 12);                                  // sent | no_email | failed
            $t->string('sent_to', 150)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['ar_invoice_id', 'stage']);
        });
    }

    public function down(): void
    {
        foreach (['ar_reminders', 'ar_allocations', 'ar_credit_notes', 'ar_invoice_lines', 'ar_invoices', 'ar_recurring'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
