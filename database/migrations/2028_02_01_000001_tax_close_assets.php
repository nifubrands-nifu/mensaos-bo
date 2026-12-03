<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tax codes and invoice tax, eTIMS submissions, fixed assets and depreciation, accruals and prepayments, and the month-end close checklist. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_codes', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name', 100);
            $t->string('kind', 12);                                   // vat, wht, corporate, payroll, other
            $t->decimal('rate_pct', 6, 3)->default(0);
            $t->boolean('exempt')->default(false);                    // an exemption: no tax and not on the return's taxable lines
            $t->string('applies_to', 10)->default('both');            // sales, purchases, both
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::table('suppliers', function (Blueprint $t) {
            $t->string('tax_pin', 20)->nullable();                    // the supplier's tax PIN, needed to report their invoices to eTIMS
            $t->boolean('vat_exempt')->default(false);
            $t->foreignId('wht_code_id')->nullable()->constrained('tax_codes')->nullOnDelete();
        });
        Schema::table('supplier_invoices', function (Blueprint $t) {
            $t->bigInteger('taxable_cents')->default(0);
            $t->bigInteger('tax_cents')->default(0);                  // VAT inside the stated total
            $t->bigInteger('wht_cents')->default(0);                  // withholding tax to keep back from the payment
            $t->decimal('tax_rate_pct', 6, 3)->nullable();
        });
        Schema::create('etims_submissions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supplier_invoice_id')->constrained()->cascadeOnDelete();
            $t->string('status', 10)->default('pending');             // pending, accepted, rejected, error
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->string('cu_invoice_no', 60)->nullable();              // the control unit's number for the invoice
            $t->string('receipt_ref', 120)->nullable();
            $t->json('request')->nullable();
            $t->json('response')->nullable();
            $t->string('error', 255)->nullable();
            $t->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamps();
            $t->unique('supplier_invoice_id');
        });
        Schema::create('fixed_assets', function (Blueprint $t) {
            $t->id();
            $t->string('tag', 30)->unique();
            $t->string('name', 120);
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->date('acquired_on');
            $t->unsignedBigInteger('cost_cents');
            $t->unsignedBigInteger('residual_cents')->default(0);
            $t->unsignedSmallInteger('life_months');
            $t->foreignId('asset_account_id')->constrained('gl_accounts');
            $t->foreignId('accum_account_id')->constrained('gl_accounts');
            $t->foreignId('expense_account_id')->constrained('gl_accounts');
            $t->string('status', 10)->default('active');              // active, disposed
            $t->date('disposed_on')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('depreciation_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('fixed_asset_id')->constrained()->cascadeOnDelete();
            $t->string('period', 7);
            $t->unsignedBigInteger('amount_cents');
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->timestamps();
            $t->unique(['fixed_asset_id', 'period']);
        });
        Schema::create('deferrals', function (Blueprint $t) {         // a prepayment spread over months, or an accrual booked now and reversed next month
            $t->id();
            $t->string('kind', 12);                                   // prepayment, accrual
            $t->string('description', 160);
            $t->unsignedBigInteger('total_cents');
            $t->string('start_period', 7);
            $t->unsignedSmallInteger('months')->default(1);
            $t->foreignId('expense_account_id')->constrained('gl_accounts');
            $t->foreignId('balance_account_id')->constrained('gl_accounts');   // prepaid asset, or accrued liability
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status', 10)->default('active');              // active, done, cancelled
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('deferral_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('deferral_id')->constrained()->cascadeOnDelete();
            $t->string('period', 7);
            $t->bigInteger('amount_cents');
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->timestamps();
            $t->unique(['deferral_id', 'period']);
        });
        Schema::create('close_items', function (Blueprint $t) {
            $t->id();
            $t->string('period', 7);
            $t->string('item_key', 40);
            $t->string('status', 6);                                  // done, na
            $t->string('note', 255)->nullable();
            $t->string('evidence', 255)->nullable();                  // a reference or link to the supporting document
            $t->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('done_at')->nullable();
            $t->timestamps();
            $t->unique(['period', 'item_key']);
        });
    }

    public function down(): void
    {
        foreach (['close_items', 'deferral_runs', 'deferrals', 'depreciation_runs', 'fixed_assets', 'etims_submissions'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('supplier_invoices', fn (Blueprint $t) => $t->dropColumn(['taxable_cents', 'tax_cents', 'wht_cents', 'tax_rate_pct']));
        Schema::table('suppliers', function (Blueprint $t) {
            $t->dropConstrainedForeignId('wht_code_id');
            $t->dropColumn(['tax_pin', 'vat_exempt']);
        });
        Schema::dropIfExists('tax_codes');
    }
};
