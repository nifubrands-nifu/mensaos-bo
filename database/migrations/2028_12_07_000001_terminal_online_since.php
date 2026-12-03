<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('terminals', function (Blueprint $t) {
            $t->timestamp('online_since')->nullable();   // when the till last came back after being silent: "online since 09:02"
        });
    }

    public function down(): void
    {
        Schema::table('terminals', fn (Blueprint $t) => $t->dropColumn('online_since'));
    }
};
