<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_charges', function (Blueprint $t) {
            $t->bigInteger('recovered_cents')->default(0)->after('amount_cents');
        });
        // A part (or all) of a staff charge taken from one payroll run. planned -> recovered when the run is approved; cancelled if the run is voided.
        Schema::create('staff_charge_deductions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('staff_charge_id')->constrained('staff_charges')->cascadeOnDelete();
            $t->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained('employees');
            $t->bigInteger('amount_cents');
            $t->string('status', 10)->default('planned');            // planned | recovered | cancelled
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['payroll_run_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_charge_deductions');
        Schema::table('staff_charges', fn (Blueprint $t) => $t->dropColumn('recovered_cents'));
    }
};
