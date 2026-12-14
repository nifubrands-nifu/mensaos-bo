<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Special days and expected events (public holidays, protests, weather, promotions, closures) and how much they are expected to move sales. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forecast_factors', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();   // none = every site
            $t->string('name', 120);
            $t->string('kind', 20)->default('other');
            $t->date('starts_on');
            $t->date('ends_on')->nullable();                                           // none = a single day
            $t->smallInteger('effect_pct')->default(0);                               // -100 = closed, +30 = 30% more
            $t->boolean('yearly')->default(false);                                     // the same dates every year
            $t->boolean('is_active')->default(true);
            $t->string('note', 300)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['is_active', 'starts_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forecast_factors');
    }
};
