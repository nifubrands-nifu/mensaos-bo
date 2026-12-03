<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80)->unique();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('job_titles', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80)->unique();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('pos_role_templates', function (Blueprint $t) {      // what a POS sign-in may do: a base POS role plus action permissions
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name', 80);
            $t->string('pos_role', 20)->default('server');                  // the POS's own role word (manager, server)
            $t->json('permissions');                                        // list of POS permission codes
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->nullable()->unique();                 // EMP-00001; also the stable code the POS knows the person by
            $t->string('first_name', 60);
            $t->string('last_name', 60);
            $t->string('display_name', 80);                                 // what the POS shows
            $t->string('email', 150)->nullable();
            $t->string('phone', 40)->nullable();
            $t->foreignId('job_title_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('manager_id')->nullable()->constrained('employees')->nullOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();   // the back-office login of this person, if any
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->string('status', 10)->default('pending');                   // pending, active, suspended, left
            $t->string('status_reason', 255)->nullable();
            $t->foreignId('pos_role_template_id')->nullable()->constrained('pos_role_templates')->nullOnDelete();
            $t->string('pin_hash', 100)->nullable();                        // bcrypt, as the POS stores it; never the PIN itself
            $t->string('pin_lookup', 64)->nullable()->unique();             // keyed hash, only to keep PINs unique across staff
            $t->timestamp('pin_set_at')->nullable();
            $t->timestamps();
            $t->index('status');
        });
        Schema::create('employee_assignments', function (Blueprint $t) {    // where a person works, from and to
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->foreignId('site_id')->constrained();
            $t->foreignId('job_title_id')->nullable()->constrained()->nullOnDelete();
            $t->boolean('is_primary')->default(false);
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->timestamps();
            $t->index(['employee_id', 'site_id']);
        });
        Schema::create('employee_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('type', 20);                                         // contract, id, permit, certificate, medical, other
            $t->string('title', 120);
            $t->string('reference', 80)->nullable();
            $t->date('issued_on')->nullable();
            $t->date('expires_on')->nullable();
            $t->date('retain_until')->nullable();                           // retention: not removable before this date
            $t->string('file_path', 255)->nullable();
            $t->string('file_name', 190)->nullable();
            $t->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('removed_at')->nullable();
            $t->string('removed_reason', 255)->nullable();
            $t->timestamps();
            $t->index('expires_on');
        });
    }

    public function down(): void
    {
        foreach (['employee_documents', 'employee_assignments', 'employees', 'pos_role_templates', 'job_titles', 'departments'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
