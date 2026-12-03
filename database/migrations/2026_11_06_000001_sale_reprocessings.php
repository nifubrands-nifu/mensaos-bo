<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_reprocessings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('pos_order_id');
            $t->unsignedBigInteger('from_shift_id')->nullable();     // POS shift ids, as in sales.pos_shift_id
            $t->unsignedBigInteger('to_shift_id');
            $t->string('batch_key', 64);                              // one per request: sending it twice changes nothing
            $t->string('reason', 255);
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['batch_key', 'pos_order_id']);
            $t->index(['site_id', 'pos_order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_reprocessings');
    }
};
