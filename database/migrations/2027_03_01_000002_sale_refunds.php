<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Refunds as rows. Before this, a refund event that reached the Back Office before its payment was dropped. Existing refunded amounts are kept
 * as one "legacy" row per payment (negative pos_refund_id), so nothing already reported changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_refunds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->bigInteger('pos_refund_id');                 // negative = carried over from before refunds were kept as rows
            $t->unsignedBigInteger('pos_payment_id')->index();
            $t->unsignedBigInteger('pos_order_id')->nullable();
            $t->bigInteger('amount_cents');
            $t->timestamp('refunded_at')->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'pos_refund_id']);
        });
        DB::table('sale_payments')->where('refunded_cents', '>', 0)->orderBy('id')->each(function ($p) {
            DB::table('sale_refunds')->insert(['site_id' => $p->site_id, 'pos_refund_id' => -$p->pos_payment_id, 'pos_payment_id' => $p->pos_payment_id, 'pos_order_id' => $p->pos_order_id,
                'amount_cents' => $p->refunded_cents, 'refunded_at' => $p->paid_at, 'created_at' => now(), 'updated_at' => now()]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_refunds');
    }
};
