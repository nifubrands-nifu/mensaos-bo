<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $t) {
            $t->integer('transfer_difference_cents')->nullable();   // what the main till counted minus what this till handed over
        });
    }

    public function down(): void
    {
        Schema::table('shifts', fn (Blueprint $t) => $t->dropColumn('transfer_difference_cents'));
    }
};
