<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which way each clock event was made (PIN on the POS, or a biometric reader), so HR can see and audit it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $t) {
            $t->string('in_source', 20)->nullable()->after('source');
            $t->string('out_source', 20)->nullable()->after('in_source');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $t) {
            $t->dropColumn(['in_source', 'out_source']);
        });
    }
};
