<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ticket purchases belong to a member (matched by phone, or signed in) so they earn points, and can be paid partly with points. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_orders', function (Blueprint $t) {
            $t->foreignId('customer_id')->nullable()->after('site_id')->constrained('customers')->nullOnDelete();
            $t->unsignedInteger('points_redeemed')->default(0);
            $t->unsignedInteger('discount_cents')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('ticket_orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('customer_id');
            $t->dropColumn(['points_redeemed', 'discount_cents']);
        });
    }
};
