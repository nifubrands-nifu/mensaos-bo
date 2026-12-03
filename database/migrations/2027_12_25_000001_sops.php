<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sops', function (Blueprint $t) {
            $t->id();
            $t->string('title', 120);
            $t->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedSmallInteger('review_months')->nullable();        // how often it must be looked at again
            $t->date('next_review_on')->nullable();
            $t->unsignedBigInteger('current_version_id')->nullable();     // the published version staff read
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        // Every edit is a new version. Published versions are archived when replaced, never deleted.
        Schema::create('sop_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sop_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('number');
            $t->longText('body');
            $t->string('change_note', 255)->nullable();
            $t->string('status', 10)->default('draft');                   // draft, published, archived
            $t->timestamp('published_at')->nullable();
            $t->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['sop_id', 'number']);
        });
        // Who must read it: an employee with one of the job titles (any, if blank) assigned to one of the sites (any, if blank). No rows = open library.
        Schema::create('sop_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sop_id')->constrained()->cascadeOnDelete();
            $t->foreignId('job_title_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
        });
        Schema::create('sop_acknowledgements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sop_version_id')->constrained('sop_versions')->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->timestamp('acknowledged_at');
            $t->unique(['sop_version_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sop_acknowledgements');
        Schema::dropIfExists('sop_assignments');
        Schema::dropIfExists('sop_versions');
        Schema::dropIfExists('sops');
    }
};
