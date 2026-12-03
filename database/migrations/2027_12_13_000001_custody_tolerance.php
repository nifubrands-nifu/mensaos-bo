<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who has a storage in their care, from one signed handover to the next.
        Schema::create('custody_periods', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('storage_id')->constrained('storages')->cascadeOnDelete();
            $t->timestamp('opened_at');
            $t->timestamp('closed_at')->nullable();
            $t->unsignedBigInteger('closed_by_handover_id')->nullable();
            $t->index(['storage_id', 'closed_at']);
        });
        Schema::create('custody_period_custodians', function (Blueprint $t) {
            $t->id();
            $t->foreignId('custody_period_id')->constrained('custody_periods')->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained('employees');
            $t->timestamp('from_at');
            $t->timestamp('to_at')->nullable();                       // blank = until the period closes
        });
        Schema::create('handovers', function (Blueprint $t) {
            $t->id();
            $t->string('number', 24)->nullable()->unique();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('storage_id')->constrained('storages');
            $t->json('outgoing_ids');
            $t->json('incoming_ids');
            $t->foreignId('stock_count_id')->nullable()->constrained('stock_counts')->nullOnDelete();
            $t->string('status', 10)->default('counting');            // counting, signed, cancelled
            $t->string('note', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('signed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tolerance_rules', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('scope', 8);                                    // storage | site
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('storage_id')->nullable()->constrained('storages')->cascadeOnDelete();
            $t->string('basis', 12);                                   // usage_pct | purchase_pct | value_cap
            $t->decimal('allowed', 12, 3);                             // percent, or money for a cap
            $t->decimal('amber_multiple', 6, 2)->default(2);           // loss up to this many times the allowance is amber, beyond it red
            $t->date('effective_from');
            $t->boolean('is_active')->default(true);
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('tolerance_acks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tolerance_rule_id')->constrained('tolerance_rules')->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained('employees');
            $t->timestamp('acknowledged_at');
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->unique(['tolerance_rule_id', 'employee_id']);
        });
        // How the excess of a count ends. A charge-back goes proposed, approved, acknowledged, then after the dispute window released to payroll.
        Schema::create('variance_dispositions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_reconciliation_id')->constrained('stock_reconciliations')->cascadeOnDelete();
            $t->string('kind', 14);                                    // reclassify | writeoff | chargeback | supplier_claim | insurance_claim
            $t->bigInteger('amount_cents');
            $t->bigInteger('penalty_cents')->default(0);               // charge-back only: a fine on top of cost
            $t->foreignId('employee_id')->nullable()->constrained('employees');
            $t->foreignId('gl_account_id')->nullable()->constrained('gl_accounts');   // reclassify: where the loss really belongs
            $t->foreignId('supplier_id')->nullable()->constrained('suppliers');
            $t->string('status', 12)->default('posted');               // posted | proposed | approved | acknowledged | disputed | released | cancelled
            $t->string('reason', 250)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('acknowledged_at')->nullable();
            $t->date('dispute_until')->nullable();
            $t->string('dispute_note', 250)->nullable();
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['variance_dispositions', 'tolerance_acks', 'tolerance_rules', 'handovers', 'custody_period_custodians', 'custody_periods'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
