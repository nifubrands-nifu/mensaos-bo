<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incentive_programs', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->string('notes', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();      // blank = every site
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->string('basis', 12)->default('personal');                              // personal sales | place (sales at a production place) | order (each order)
            $t->string('place', 40)->nullable();                                       // production place code or name; blank = all
            $t->string('kind', 12)->default('pay');                                    // pay (remuneration) | info (shown, never paid)
            $t->string('mode', 10)->default('revenue');                                // fixed | revenue (thresholds) | quantity
            $t->string('unit', 8)->default('percent');                                 // amount | percent (revenue and fixed modes)
            $t->string('period', 8)->default('shift');                                 // shift | range | all | month
            $t->boolean('once')->default(false);                                       // accrue once: only the highest threshold reached is paid / quantity pays once
            $t->boolean('progressive')->default(false);                                // percent from the threshold line onward
            $t->string('share', 8)->default('everyone');                               // everyone | split (divide among the people who qualify)
            $t->bigInteger('fixed_cents')->default(0);
            $t->decimal('fixed_percent', 7, 3)->default(0);
            $t->string('restrict_on', 10)->default('none');                            // none | category | item
            $t->json('restrictions')->nullable();                                      // category names or item names/SKUs
            $t->json('tiers')->nullable();                                             // [{name, from_cents, amount_cents, percent}]
            $t->json('rules')->nullable();                                             // quantity: [{match, every, amount_cents}]
            $t->json('designations')->nullable();                                      // job title ids taking part
            $t->json('employees')->nullable();                                         // employee ids taking part
            $t->timestamps();
        });
        Schema::create('incentive_accruals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('program_id')->constrained('incentive_programs')->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('period_key', 40);                                              // shift:SITE:ID, month:2028-12, order:SITE:ID, range, all
            $t->string('label', 120);
            $t->date('business_date')->nullable()->index();
            $t->bigInteger('basis_cents')->default(0);
            $t->decimal('qty', 10, 3)->default(0);
            $t->bigInteger('amount_cents')->default(0);
            $t->boolean('payable')->default(true);                                     // false for information programs
            $t->string('note', 255)->nullable();
            $t->foreignId('payroll_adjustment_id')->nullable()->constrained('payroll_adjustments')->nullOnDelete();
            $t->timestamps();
            $t->unique(['program_id', 'employee_id', 'period_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incentive_accruals');
        Schema::dropIfExists('incentive_programs');
    }
};
