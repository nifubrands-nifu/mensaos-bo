<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('statutory_rates', function (Blueprint $t) {        // dated, sourced, approved versions of PAYE, NSSF, SHIF and housing levy rules
            $t->id();
            $t->string('kind', 16);                                         // paye, nssf, shif, housing_levy
            $t->date('effective_from');
            $t->json('params');
            $t->string('source', 255);                                      // where the figures come from (act, notice, circular)
            $t->string('status', 10)->default('draft');                     // draft, approved (immutable once approved)
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->index(['kind', 'effective_from']);
        });
        Schema::create('pay_components', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name', 80);
            $t->string('kind', 10);                                         // earning or deduction
            $t->boolean('is_taxable')->default(true);                       // earnings only
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('employee_pay_profiles', function (Blueprint $t) {   // effective-dated: a raise is a new row, never an edit
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->date('effective_from');
            $t->string('pay_type', 10);                                     // monthly, hourly, excluded
            $t->unsignedBigInteger('base_cents')->default(0);               // monthly salary, or the hourly rate
            $t->string('currency', 3);
            $t->decimal('overtime_multiplier', 4, 2)->nullable();           // hourly staff: overtime hours are paid at rate x this
            $t->boolean('pays_paye')->default(true);
            $t->boolean('pays_nssf')->default(true);
            $t->boolean('pays_shif')->default(true);
            $t->boolean('pays_housing')->default(true);
            $t->boolean('personal_relief')->default(true);
            $t->unsignedBigInteger('insurance_premium_cents')->default(0);  // monthly premium that qualifies for insurance relief
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['employee_id', 'effective_from']);
        });
        Schema::create('employee_pay_items', function (Blueprint $t) {      // recurring allowances and deductions
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->foreignId('pay_component_id')->constrained();
            $t->unsignedBigInteger('amount_cents');
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->string('note', 255)->nullable();
            $t->timestamps();
        });
        Schema::create('employee_tax_ids', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->unique()->constrained();
            $t->string('kra_pin', 20)->nullable()->unique();
            $t->string('nssf_number', 30)->nullable();
            $t->string('shif_number', 30)->nullable();
            $t->timestamps();
        });
        Schema::create('payroll_runs', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->nullable()->unique();
            $t->date('period_start');
            $t->date('period_end');
            $t->string('currency', 3);
            $t->string('status', 10)->default('draft');                     // draft, calculated, approved, paid, cancelled, voided
            $t->string('status_reason', 255)->nullable();
            $t->json('issues')->nullable();                                 // what blocks approval
            $t->unsignedInteger('payslip_count')->default(0);
            $t->bigInteger('gross_cents')->default(0);
            $t->bigInteger('net_cents')->default(0);
            $t->bigInteger('employer_cost_cents')->default(0);
            $t->foreignId('financial_account_id')->nullable()->constrained();
            $t->string('payment_reference', 80)->nullable();
            $t->unsignedBigInteger('payment_entry_id')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('calculated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('calculated_at')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->index(['period_start', 'status']);
        });
        Schema::create('payroll_adjustments', function (Blueprint $t) {     // one-off bonus, advance, correction for one run
            $t->id();
            $t->foreignId('payroll_run_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained();
            $t->string('kind', 10);                                         // earning or deduction
            $t->string('label', 80);
            $t->unsignedBigInteger('amount_cents');
            $t->boolean('is_taxable')->default(true);
            $t->string('reason', 255);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('payslips', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payroll_run_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained();
            $t->string('number', 24)->nullable()->unique();
            $t->bigInteger('gross_cents');                                  // everything paid in cash terms
            $t->bigInteger('taxable_cents');                                // statutory base: taxable earnings
            $t->bigInteger('taxable_after_cents');                          // taxable pay after deductible contributions
            $t->bigInteger('paye_cents')->default(0);
            $t->bigInteger('nssf_employee_cents')->default(0);
            $t->bigInteger('nssf_employer_cents')->default(0);
            $t->bigInteger('shif_cents')->default(0);
            $t->bigInteger('housing_employee_cents')->default(0);
            $t->bigInteger('housing_employer_cents')->default(0);
            $t->bigInteger('other_deductions_cents')->default(0);
            $t->bigInteger('net_cents');
            $t->json('lines');                                              // itemised earnings and deductions
            $t->json('snapshot');                                           // the rates, profile and employee details used, so history never changes
            $t->json('warnings')->nullable();
            $t->string('email_status', 10)->default('pending');             // pending, sent, failed, no_email
            $t->timestamp('emailed_at')->nullable();
            $t->string('email_error', 255)->nullable();
            $t->unsignedSmallInteger('email_attempts')->default(0);
            $t->timestamps();
            $t->unique(['payroll_run_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        foreach (['payslips', 'payroll_adjustments', 'payroll_runs', 'employee_tax_ids', 'employee_pay_items', 'employee_pay_profiles', 'pay_components', 'statutory_rates'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
