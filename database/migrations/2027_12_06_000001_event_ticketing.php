<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $t) {
            $t->boolean('is_ticketed')->default(false);
        });
        // What can be bought for an event, how many there are, and when they are on sale.
        Schema::create('ticket_types', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->unsignedInteger('price_cents')->default(0);
            $t->unsignedInteger('capacity');
            $t->unsignedSmallInteger('per_order_max')->default(10);
            $t->timestamp('sales_start')->nullable();
            $t->timestamp('sales_end')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['event_id', 'name']);
        });
        // One purchase, taken at the counter. Its money is one account entry (and one reversal when refunded).
        Schema::create('ticket_orders', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();                      // TKO-000001
            $t->foreignId('event_id')->constrained()->cascadeOnDelete();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('buyer_name', 100);
            $t->string('phone', 40)->nullable();
            $t->string('email', 120)->nullable();
            $t->unsignedInteger('total_cents')->default(0);
            $t->string('method', 10)->default('cash');               // cash | mpesa | card | bank | free
            $t->string('reference', 80)->nullable();
            $t->string('status', 10)->default('paid');               // paid | refunded
            $t->foreignId('financial_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            $t->foreignId('account_entry_id')->nullable();
            $t->foreignId('refund_entry_id')->nullable();
            $t->string('refund_reason', 255)->nullable();
            $t->timestamp('refunded_at')->nullable();
            $t->string('request_key', 64)->nullable()->unique();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('tickets', function (Blueprint $t) {
            $t->id();
            $t->string('code', 16)->unique();                        // what the QR carries
            $t->foreignId('ticket_order_id')->constrained('ticket_orders')->cascadeOnDelete();
            $t->foreignId('event_id')->constrained()->cascadeOnDelete();
            $t->foreignId('ticket_type_id')->constrained('ticket_types');
            $t->string('holder_name', 100)->nullable();
            $t->unsignedInteger('price_cents')->default(0);
            $t->string('status', 8)->default('valid');               // valid | used | void
            $t->timestamp('used_at')->nullable();
            $t->foreignId('used_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('ticket_orders');
        Schema::dropIfExists('ticket_types');
        Schema::table('events', fn (Blueprint $t) => $t->dropColumn('is_ticketed'));
    }
};
