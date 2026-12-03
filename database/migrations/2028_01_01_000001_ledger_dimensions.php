<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Analytical dimensions on every journal line, and the extra journal states (draft, approved) with who did what and when. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dimensions', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20);                         // company, cost_centre, revenue_centre, outlet, project, segment, channel (departments live in HR)
            $t->string('code', 30);
            $t->string('name', 120);
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();   // an outlet or cost centre that belongs to one branch
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['kind', 'code']);
        });

        Schema::table('journal_lines', function (Blueprint $t) {
            foreach (['company_id', 'cost_centre_id', 'revenue_centre_id', 'outlet_id', 'project_id', 'segment_id', 'channel_id'] as $c) {
                $t->foreignId($c)->nullable()->constrained('dimensions')->nullOnDelete();
            }
            $t->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $t->unsignedBigInteger('supplier_id')->nullable()->index();
            $t->unsignedBigInteger('employee_id')->nullable()->index();
            $t->string('category', 60)->nullable()->index();
            $t->index(['outlet_id']);
            $t->index(['department_id']);
            $t->index(['cost_centre_id']);
        });

        Schema::table('journal_entries', function (Blueprint $t) {
            $t->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('submitted_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('posted_at')->nullable();
            $t->unsignedBigInteger('replaces_id')->nullable()->index();      // the entry this one replaces (after a reversal)
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $t) {
            foreach (['submitted_by', 'approved_by', 'posted_by'] as $c) {
                $t->dropConstrainedForeignId($c);
            }
            $t->dropIndex(['replaces_id']);
        });
        Schema::table('journal_entries', function (Blueprint $t) {
            $t->dropColumn(['submitted_at', 'approved_at', 'posted_at', 'replaces_id']);
        });
        if (\Illuminate\Support\Facades\DB::getDriverName() === 'sqlite') {   // sqlite will not drop a column that still has an index
            foreach (['company_id', 'cost_centre_id', 'revenue_centre_id', 'outlet_id', 'project_id', 'segment_id', 'channel_id', 'department_id'] as $c) {
                \Illuminate\Support\Facades\DB::statement('DROP INDEX IF EXISTS journal_lines_'.$c.'_index');
            }
        }
        Schema::table('journal_lines', function (Blueprint $t) {
            foreach (['company_id', 'cost_centre_id', 'revenue_centre_id', 'outlet_id', 'project_id', 'segment_id', 'channel_id', 'department_id'] as $c) {
                $t->dropConstrainedForeignId($c);
            }
            $t->dropIndex(['supplier_id']);
            $t->dropIndex(['employee_id']);
            $t->dropIndex(['category']);
        });
        Schema::table('journal_lines', function (Blueprint $t) {
            $t->dropColumn(['supplier_id', 'employee_id', 'category']);
        });
        Schema::dropIfExists('dimensions');
    }
};
