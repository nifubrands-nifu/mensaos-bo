<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compliance_kinds', function (Blueprint $t) {
            $t->boolean('blocks_rota')->default(false);                       // a lapsed one stops the person being put on the rota
            $t->unsignedSmallInteger('grace_days')->default(0);               // days after expiry they may still be rostered, with a warning
        });
        // Which job titles must hold the certificate (on top of "required for everyone").
        Schema::create('compliance_kind_job_titles', function (Blueprint $t) {
            $t->foreignId('kind_id')->constrained('compliance_kinds')->cascadeOnDelete();
            $t->foreignId('job_title_id')->constrained()->cascadeOnDelete();
            $t->primary(['kind_id', 'job_title_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compliance_kind_job_titles');
        Schema::table('compliance_kinds', function (Blueprint $t) {
            $t->dropColumn(['blocks_rota', 'grace_days']);
        });
    }
};
