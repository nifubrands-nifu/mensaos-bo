<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mpesa_transactions', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 3);                                   // stk (the till asked the guest's phone) | c2b (the guest paid the paybill or till)
            $t->string('trans_id', 40)->nullable()->unique();         // the M-Pesa receipt code, e.g. QK12ABC345; one row per code
            $t->string('checkout_request_id', 80)->nullable()->unique();
            $t->string('shortcode', 20)->nullable();
            $t->unsignedBigInteger('amount_cents')->default(0);
            $t->string('phone_masked', 20)->nullable();              // 2547•••123: the full number is never kept
            $t->string('payer', 80)->nullable();
            $t->string('bill_ref', 60)->nullable()->index();          // the account number the guest typed (C2B)
            $t->dateTime('trans_time')->nullable();
            $t->string('status', 10)->default('received');           // received (money in, not yet matched to a bill) | claimed | failed
            $t->string('failure', 200)->nullable();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('order_ref', 40)->nullable();
            $t->timestamp('claimed_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'kind']);
            $t->index('trans_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mpesa_transactions');
    }
};
