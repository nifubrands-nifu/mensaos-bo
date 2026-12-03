<?php

use App\Support\ChartDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One decision for each way of paying that brought money in (checked against the bank or M-Pesa) and one for the cash.
        Schema::create('shift_reconciliations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
            $t->string('kind', 6);                                    // mode | cash
            $t->string('mode_label', 100)->default('');
            $t->bigInteger('system_cents');                           // what the POS says
            $t->bigInteger('received_cents')->nullable();             // what the bank or M-Pesa statement shows (modes)
            $t->bigInteger('difference_cents')->default(0);          // positive = short
            $t->string('outcome', 10);                                // verified | over | staff | writeoff
            $t->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $t->string('reason', 250)->nullable();
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->boolean('till_reverse')->default(false);               // a cash shortage that was written off (or put on someone else) must come off the cashier's staff account on the till: it rides back with the heartbeat
            $t->unique(['shift_id', 'kind', 'mode_label']);
        });
        // What a member of staff owes the business after a till difference was put on them.
        Schema::create('staff_charges', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $t->bigInteger('amount_cents');
            $t->string('source', 20)->default('till_shift');
            $t->foreignId('shift_id')->nullable()->constrained('shifts')->nullOnDelete();
            $t->foreignId('reconciliation_id')->nullable()->constrained('shift_reconciliations')->nullOnDelete();
            $t->string('reason', 250)->nullable();
            $t->string('status', 10)->default('open');                // open | recovered
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['employee_id', 'status']);
        });

        $now = now();
        foreach (['till_writeoff', 'staff_receivable'] as $key) {
            [$code, $name, $type, $class] = ChartDefaults::ACCOUNTS[$key];
            if (! DB::table('gl_accounts')->where('system_key', $key)->exists() && ! DB::table('gl_accounts')->where('code', $code)->exists()) {
                DB::table('gl_accounts')->insert(['code' => $code, 'name' => $name, 'type' => $type, 'class' => $class, 'system_key' => $key, 'cf_item_id' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_charges');
        Schema::dropIfExists('shift_reconciliations');
    }
};
