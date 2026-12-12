<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Named shifts to pick from when building the rota: Morning 07:00-15:00, Evening 15:00-23:00 and so on.
        Schema::create('shift_types', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();   // blank = every site
            $t->string('name', 40);
            $t->string('start_time', 5);
            $t->string('end_time', 5);
            $t->unsignedSmallInteger('break_minutes')->default(0);
            $t->string('color', 7)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::table('rota_shifts', function (Blueprint $t) {
            $t->foreignId('shift_type_id')->nullable()->after('job_title_id')->constrained('shift_types')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rota_shifts', function (Blueprint $t) {
            $t->dropConstrainedForeignId('shift_type_id');
        });
        Schema::dropIfExists('shift_types');
    }
};
