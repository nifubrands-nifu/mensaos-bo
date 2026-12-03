<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A spot-check form: the things an inspector looks at, and the score needed to pass.
        Schema::create('inspection_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained();
            $t->string('name', 120);
            $t->json('items');                                            // list of criteria texts
            $t->unsignedTinyInteger('pass_mark')->default(80);            // percent
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('inspections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained();
            $t->foreignId('inspection_template_id')->nullable()->constrained('inspection_templates')->nullOnDelete();
            $t->string('name', 120);                                      // kept even if the template changes or is deleted
            $t->foreignId('employee_id')->nullable()->constrained();      // whose work was judged
            $t->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $t->foreignId('inspector_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('zone', 80)->nullable();
            $t->json('results');                                          // [{text, result: pass|fail|na}]
            $t->unsignedTinyInteger('score_pct')->nullable();             // pass / (pass + fail); blank if everything was n/a
            $t->unsignedTinyInteger('pass_mark')->default(80);
            $t->boolean('passed')->default(false);
            $t->string('notes', 500)->nullable();
            $t->timestamp('inspected_at');
            $t->timestamps();
            $t->index(['site_id', 'inspected_at']);
            $t->index(['employee_id', 'inspected_at']);
        });
        Schema::create('task_photos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('task_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $t->string('path', 200);
            $t->unsignedInteger('bytes')->default(0);
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::table('task_templates', function (Blueprint $t) {
            $t->boolean('require_photo')->default(false);
            $t->foreignId('inspection_template_id')->nullable()->constrained('inspection_templates')->nullOnDelete();
            $t->unsignedTinyInteger('inspect_pct')->default(0);           // share of handed-in tasks picked for a spot check
        });
        Schema::table('tasks', function (Blueprint $t) {
            $t->boolean('require_photo')->default(false);
            $t->foreignId('inspection_template_id')->nullable()->constrained('inspection_templates')->nullOnDelete();
            $t->boolean('inspect_required')->default(false);              // picked for a spot check when handed in
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $t) {
            $t->dropConstrainedForeignId('inspection_template_id');
            $t->dropColumn(['require_photo', 'inspect_required']);
        });
        Schema::table('task_templates', function (Blueprint $t) {
            $t->dropConstrainedForeignId('inspection_template_id');
            $t->dropColumn(['require_photo', 'inspect_pct']);
        });
        Schema::dropIfExists('task_photos');
        Schema::dropIfExists('inspections');
        Schema::dropIfExists('inspection_templates');
    }
};
