<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A repeating duty (a task or a checklist) for a site: which days, when it is due, and who gets it from the rota.
        Schema::create('task_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained();
            $t->string('title', 120);
            $t->string('kind', 10)->default('checklist');                 // task or checklist
            $t->foreignId('job_title_id')->nullable()->constrained()->nullOnDelete();   // blank = anyone rostered at the site that day
            $t->string('assign_mode', 6)->default('each');                // each rostered person gets one, or pool (one task, first to take it)
            $t->string('days', 20)->default('1,2,3,4,5,6,7');             // ISO weekdays
            $t->string('due_time', 5)->default('12:00');                  // site-local HH:MM; due on the work date
            $t->unsignedTinyInteger('priority')->default(1);              // 1 normal, 2 high
            $t->unsignedSmallInteger('estimated_minutes')->nullable();
            $t->text('instructions')->nullable();
            $t->json('steps')->nullable();                                // list of step texts
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['site_id', 'is_active']);
        });
        // One piece of work on one day. Generated from a template or created by hand.
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained();
            $t->foreignId('template_id')->nullable()->constrained('task_templates')->nullOnDelete();
            $t->string('title', 120);
            $t->string('kind', 10)->default('task');
            $t->text('instructions')->nullable();
            $t->unsignedTinyInteger('priority')->default(1);
            $t->unsignedSmallInteger('estimated_minutes')->nullable();
            $t->date('work_date');
            $t->timestamp('due_at');
            $t->foreignId('employee_id')->nullable()->constrained();      // blank = a pool task nobody has taken yet
            $t->foreignId('job_title_id')->nullable()->constrained()->nullOnDelete();   // who may take a pool task
            $t->string('status', 12)->default('open');                    // open, in_progress, submitted, verified, cancelled
            $t->json('steps')->nullable();                                // [{text, done, at}]
            $t->text('note')->nullable();                                 // the worker's note on submitting
            $t->unsignedSmallInteger('rework_count')->default(0);
            $t->string('reject_reason', 255)->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('verified_at')->nullable();
            $t->string('verify_note', 255)->nullable();
            $t->timestamp('escalated_at')->nullable();                    // when managers were told it is overdue
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['template_id', 'work_date', 'employee_id']);
            $t->index(['site_id', 'work_date']);
            $t->index(['employee_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('task_templates');
    }
};
