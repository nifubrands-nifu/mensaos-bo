<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A voucher whose payment was refunded at the till is cancelled for good: null and void.
        Schema::hasColumn('tickets', 'voucher_voided_at') || Schema::table('tickets', function (Blueprint $t) {
            $t->timestamp('voucher_voided_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::hasColumn('tickets', 'voucher_voided_at') && Schema::table('tickets', function (Blueprint $t) {
            $t->dropColumn('voucher_voided_at');
        });
    }
};
