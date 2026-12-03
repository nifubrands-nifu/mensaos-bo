<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $t) {
            $t->boolean('online_sales')->default(false);
            $t->foreignId('online_account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();   // where online money is recorded
        });
        // An online order is created unpaid ("pending") and holds its tickets until it is paid or the hold runs out.
        Schema::table('ticket_orders', function (Blueprint $t) {
            $t->string('channel', 8)->default('counter');            // counter | online
            $t->string('public_token', 40)->nullable()->unique();     // the buyer's secret link
            $t->timestamp('expires_at')->nullable();                  // the hold on a pending order
            $t->timestamp('paid_at')->nullable();
            $t->string('provider', 10)->nullable();                   // mpesa | pesapal
            $t->string('provider_ref', 80)->nullable()->index();      // CheckoutRequestID or Pesapal order tracking id
            $t->string('failure', 200)->nullable();
            $t->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table('ticket_orders', function (Blueprint $t) {
            $t->dropIndex(['status', 'expires_at']);
            $t->dropUnique(['public_token']);     // sqlite will not drop a column that is still indexed
            $t->dropIndex(['provider_ref']);
        });
        Schema::table('ticket_orders', function (Blueprint $t) {
            $t->dropColumn(['channel', 'public_token', 'expires_at', 'paid_at', 'provider', 'provider_ref', 'failure']);
        });
        Schema::table('events', function (Blueprint $t) {
            $t->dropConstrainedForeignId('online_account_id');
            $t->dropColumn('online_sales');
        });
    }
};
