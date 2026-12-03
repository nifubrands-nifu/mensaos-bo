<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holidays', function (Blueprint $t) {
            $t->id();
            $t->date('on_date')->unique();
            $t->string('name', 80);
            $t->timestamps();
        });
        Schema::create('leave_types', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name', 80);
            $t->boolean('is_paid')->default(true);
            $t->decimal('annual_days', 5, 1)->default(0);                 // granted each year by "grant annual leave"
            $t->boolean('allow_negative')->default(false);                // unpaid and similar types may go below zero
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('leave_requests', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->nullable()->unique();
            $t->foreignId('employee_id')->constrained();
            $t->foreignId('leave_type_id')->constrained();
            $t->date('starts_on');
            $t->date('ends_on');
            $t->boolean('half_day')->default(false);
            $t->decimal('days', 5, 1);                                    // working days: rest days and holidays left out
            $t->string('note', 255)->nullable();
            $t->string('status', 10)->default('requested');               // requested, approved, rejected, cancelled
            $t->string('status_reason', 255)->nullable();
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->index(['employee_id', 'starts_on']);
        });
        Schema::create('leave_ledger', function (Blueprint $t) {          // append-only: a balance is the sum, a mistake is reversed
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->foreignId('leave_type_id')->constrained();
            $t->decimal('days', 6, 1);                                    // signed
            $t->string('kind', 12);                                       // annual, adjustment, taken, reversal
            $t->string('period_key', 20)->nullable();                     // annual:2026 — one grant per person, type and year
            $t->foreignId('leave_request_id')->nullable()->constrained()->nullOnDelete();
            $t->date('effective_on');
            $t->string('reason', 255)->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('reverses_id')->nullable()->unique();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['employee_id', 'leave_type_id', 'period_key']);
        });
        Schema::create('rota_shifts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained();
            $t->foreignId('employee_id')->nullable()->constrained();      // blank = an open shift to fill
            $t->foreignId('job_title_id')->nullable()->constrained()->nullOnDelete();
            $t->date('work_date');
            $t->string('start_time', 5);                                  // site-local HH:MM; an end at or before the start runs past midnight
            $t->string('end_time', 5);
            $t->unsignedSmallInteger('break_minutes')->default(0);
            $t->string('notes', 255)->nullable();
            $t->string('status', 10)->default('draft');                   // draft, published
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['site_id', 'work_date']);
            $t->index(['employee_id', 'work_date']);
        });
        Schema::create('employee_unavailability', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('weekday')->nullable();               // 1 Monday .. 7 Sunday, repeating
            $t->date('on_date')->nullable();                              // or one date
            $t->string('start_time', 5)->nullable();                      // blank = all day
            $t->string('end_time', 5)->nullable();
            $t->string('reason', 255)->nullable();
            $t->timestamps();
        });
        Schema::create('attendance_records', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->foreignId('site_id')->constrained();
            $t->string('source_ref', 60)->nullable();                     // the POS attendance session; blank for hand-entered
            $t->string('source', 20)->default('pos');                     // pos or manual
            $t->timestamp('clock_in_at')->nullable();
            $t->timestamp('clock_out_at')->nullable();
            $t->timestamp('orig_in_at')->nullable();                      // what the clock said, kept when a manager corrects
            $t->timestamp('orig_out_at')->nullable();
            $t->boolean('is_corrected')->default(false);
            $t->timestamp('voided_at')->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'source_ref']);
            $t->index(['employee_id', 'clock_in_at']);
        });
        Schema::create('attendance_corrections', function (Blueprint $t) {    // append-only evidence of every manager change
            $t->id();
            $t->foreignId('attendance_record_id')->constrained()->cascadeOnDelete();
            $t->string('action', 10);                                     // set_in, set_out, void, add
            $t->timestamp('before_at')->nullable();
            $t->timestamp('after_at')->nullable();
            $t->string('reason', 255);
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['attendance_corrections', 'attendance_records', 'employee_unavailability', 'rota_shifts', 'leave_ledger', 'leave_requests', 'leave_types', 'holidays'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
