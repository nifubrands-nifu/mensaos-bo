<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where each outlet is: delivery radius zones are measured from here.
        Schema::table('sites', function (Blueprint $t) {
            $t->decimal('latitude', 10, 7)->nullable();
            $t->decimal('longitude', 10, 7)->nullable();
        });

        // A menu made for the web (QR menu, delivery site): chosen items with optional name, description, price and hidden overrides. Auto menus list everything the outlet sells.
        Schema::create('external_menus', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->boolean('auto')->default(false);
            $t->json('items')->nullable();           // [{sku, hidden, name, description, price}]
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        // A website of one outlet. Modes: qr_menu (browse only), delivery (delivery and collection), dine_in (order from the table).
        Schema::create('websites', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->string('slug', 60)->unique();         // the first part of the address; the page is at /w/{slug}
            $t->string('mode', 12)->default('qr_menu');
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('menu_id')->nullable()->constrained('external_menus')->nullOnDelete();
            $t->boolean('is_active')->default(true);
            $t->string('domain', 120)->nullable();    // optional own domain, shown on the QR page
            $t->json('design')->nullable();           // colours, logo text, banner text
            $t->json('marketing')->nullable();        // social links, SEO title and description
            $t->json('payments')->nullable();         // methods on offer: cash, card_on_delivery, mpesa, card
            $t->json('user_fields')->nullable();      // fields asked at checkout
            $t->json('rules')->nullable();            // min order, delivery on/off, collection on/off, lead minutes
            $t->unsignedSmallInteger('qr_size')->default(256);
            $t->timestamps();
        });

        Schema::create('online_orders', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->unique();
            $t->string('token', 40)->unique();        // the guest's link to follow the order
            $t->foreignId('website_id')->constrained()->cascadeOnDelete();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('mode', 12);                    // delivery, pickup, dine_in
            $t->string('status', 14)->default('new'); // new, accepted, preparing, ready, out, completed, cancelled
            $t->json('customer')->nullable();
            $t->json('address')->nullable();
            $t->string('table_label', 20)->nullable();
            $t->json('lines');
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('subtotal_cents')->default(0);
            $t->unsignedBigInteger('fee_cents')->default(0);
            $t->unsignedBigInteger('total_cents')->default(0);
            $t->string('zone_code', 40)->nullable();
            $t->string('payment_method', 20)->default('cash');
            $t->string('payment_status', 10)->default('unpaid');   // unpaid, pending, paid, failed
            $t->string('payment_ref', 80)->nullable();
            $t->string('payment_ext', 80)->nullable();              // M-Pesa CheckoutRequestID or Pesapal tracking id
            $t->timestamp('promised_at')->nullable();
            $t->string('idem', 60)->nullable()->unique();
            $t->timestamp('pos_pulled_at')->nullable();
            $t->string('pos_state', 20)->nullable();
            $t->timestamps();
            $t->index(['site_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_orders');
        Schema::dropIfExists('websites');
        Schema::dropIfExists('external_menus');
        Schema::table('sites', function (Blueprint $t) {
            $t->dropColumn(['latitude', 'longitude']);
        });
    }
};
