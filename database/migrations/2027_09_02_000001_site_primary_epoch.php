<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Raised when a backup till is promoted. A till reporting an older epoch is the old main till and is refused (no split brain).
        Schema::table('sites', function (Blueprint $t) {
            $t->unsignedInteger('primary_epoch')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $t) => $t->dropColumn('primary_epoch'));
    }
};
