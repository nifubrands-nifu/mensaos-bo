<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $t) {
            $t->unsignedInteger('ticket_capacity')->nullable();                 // most tickets that may be sold for the whole event (blank = the types' own capacities)
            $t->string('sales_channel', 8)->default('both');                    // online = sold only on the web; both = online and at the counter / POS
        });
        Schema::table('ticket_types', function (Blueprint $t) {
            $t->string('kind', 8)->default('entrance');                         // entrance = the price is the entrance fee; voucher = the price buys a value to spend on the bill
            $t->unsignedInteger('voucher_cents')->default(0);                   // what a voucher ticket is worth on the bill
            $t->boolean('is_package')->default(false);                         // a special package with its own menu
            $t->string('description', 255)->nullable();
        });
        // The menu of a package: what is served, how many per guest, and the special price of each (tax included).
        Schema::create('ticket_package_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ticket_type_id')->constrained('ticket_types')->cascadeOnDelete();
            $t->string('sku', 60);
            $t->string('name', 120);
            $t->string('size', 40)->nullable();
            $t->unsignedSmallInteger('qty')->default(1);
            $t->unsignedInteger('special_price_cents')->default(0);             // per portion
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });
        Schema::table('tickets', function (Blueprint $t) {
            $t->unsignedInteger('voucher_cents')->default(0);                   // worth when sold
            $t->unsignedInteger('voucher_used_cents')->default(0);
            $t->timestamp('voucher_used_at')->nullable();
            $t->string('voucher_ref', 60)->nullable();                          // the POS order it paid towards
        });
        Schema::table('ticket_orders', function (Blueprint $t) {
            $t->string('pos_ref', 60)->nullable();                              // the POS receipt number
            $t->string('wa_status', 12)->nullable();                            // queued | sent | failed | no_phone
            $t->timestamp('wa_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ticket_orders', fn (Blueprint $t) => $t->dropColumn(['pos_ref', 'wa_status', 'wa_at']));
        Schema::table('tickets', fn (Blueprint $t) => $t->dropColumn(['voucher_cents', 'voucher_used_cents', 'voucher_used_at', 'voucher_ref']));
        Schema::dropIfExists('ticket_package_items');
        Schema::table('ticket_types', fn (Blueprint $t) => $t->dropColumn(['kind', 'voucher_cents', 'is_package', 'description']));
        Schema::table('events', fn (Blueprint $t) => $t->dropColumn(['ticket_capacity', 'sales_channel']));
    }
};
