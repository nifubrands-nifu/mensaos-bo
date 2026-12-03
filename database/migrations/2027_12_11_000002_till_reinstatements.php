<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A cash write-off that was undone after the till had already cleared it: the till puts the shortage back on the cashier's account (once, by id).
        Schema::create('till_reinstatements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('pos_shift_id');
            $t->unsignedBigInteger('reconciliation_id');
            $t->bigInteger('amount_cents');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['site_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('till_reinstatements');
    }
};
