<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_tables', function (Blueprint $t) {
            $t->boolean('online_bookable')->default(true);                  // false = held back for the host stand and walk-ins; guests cannot pick it online
            $t->unsignedInteger('deposit_cents')->default(0);               // a deposit to reserve this table online (VIP tables); 0 = none
        });
        Schema::table('venues', function (Blueprint $t) {
            $t->unsignedInteger('deposit_cents')->default(0);               // a deposit to reserve anything in this section online (VIP section); 0 = none
        });
    }

    public function down(): void
    {
        Schema::table('venues', fn (Blueprint $t) => $t->dropColumn('deposit_cents'));
        Schema::table('venue_tables', fn (Blueprint $t) => $t->dropColumn(['online_bookable', 'deposit_cents']));
    }
};
