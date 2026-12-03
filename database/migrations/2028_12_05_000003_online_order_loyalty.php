<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The guest who ordered (the central customer record, verified by an emailed code) and what loyalty did to the bill.
        Schema::table('online_orders', function (Blueprint $t) {
            $t->unsignedBigInteger('customer_id')->nullable()->index();
            $t->unsignedBigInteger('discount_cents')->default(0);
            $t->json('loyalty')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('online_orders', fn (Blueprint $t) => $t->dropIndex(['customer_id']));
        Schema::table('online_orders', fn (Blueprint $t) => $t->dropColumn(['customer_id', 'discount_cents', 'loyalty']));
    }
};
