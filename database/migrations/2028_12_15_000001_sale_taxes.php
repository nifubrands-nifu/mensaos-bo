<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One row per tax or levy on each closed sale, as the till worked it out: the base for tax, levy and service-charge reports used against KRA returns. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('sale_taxes') || Schema::create('sale_taxes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->date('business_date')->index();
            $t->string('code', 40)->index();
            $t->string('name', 100);
            $t->string('kind', 20)->default('tax');
            $t->decimal('rate', 8, 3)->default(0);
            $t->boolean('inclusive')->default(false);
            $t->bigInteger('taxable_cents')->default(0);
            $t->bigInteger('amount_cents')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_taxes');
    }
};
