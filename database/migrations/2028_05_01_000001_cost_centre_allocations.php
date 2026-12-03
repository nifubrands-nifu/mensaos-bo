<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('allocation_rules', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->json('source_account_ids');                                // the overhead accounts whose cost is shared out (rent, utilities, head-office labour...)
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();   // only costs on this branch; blank = every branch
            $t->string('basis', 12);                                       // revenue | headcount | equal | fixed
            $t->string('target_col', 20);                                  // department_id | cost_centre_id | revenue_centre_id | outlet_id | project_id
            $t->json('weights')->nullable();                               // {target id: weight}; fixed uses the numbers, the others use the keys as the set of targets
            $t->boolean('is_active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('allocation_results', function (Blueprint $t) {
            $t->id();
            $t->foreignId('allocation_rule_id')->constrained()->cascadeOnDelete();
            $t->string('period', 7);
            $t->unsignedBigInteger('target_id');
            $t->decimal('basis_value', 16, 3)->default(0);
            $t->bigInteger('amount_cents');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['allocation_rule_id', 'period', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('allocation_results');
        Schema::dropIfExists('allocation_rules');
    }
};
