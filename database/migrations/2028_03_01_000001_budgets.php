<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budgets', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->unsignedSmallInteger('fiscal_year');
            $t->string('kind', 12)->default('operating');         // operating | capex
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();   // null = every branch
            $t->string('status', 12)->default('draft');            // draft | approved
            $t->unsignedSmallInteger('version')->default(1);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->index(['fiscal_year', 'kind']);
        });
        Schema::create('budget_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('budget_id')->constrained()->cascadeOnDelete();
            $t->foreignId('gl_account_id')->constrained('gl_accounts');
            $t->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $t->string('period', 7);                                // YYYY-MM
            $t->bigInteger('amount_cents')->default(0);            // in the account's natural direction: revenue earned, cost incurred
            $t->timestamps();
            $t->index(['budget_id', 'period']);
        });
        Schema::create('budget_scenarios', function (Blueprint $t) {
            $t->id();
            $t->foreignId('budget_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->json('adjustments');                                // {revenue: %, cogs: %, staff: %, opex: %}
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_scenarios');
        Schema::dropIfExists('budget_lines');
        Schema::dropIfExists('budgets');
    }
};
