<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_z_reports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('pos_shift_id');
            $t->string('mode', 10);                                   // single | till | main | shift (the whole business shift)
            $t->string('register', 80)->nullable();
            $t->string('terminal', 40)->nullable();
            $t->string('cashier', 120)->nullable();
            $t->string('opened_by', 120)->nullable();
            $t->string('closed_by', 120)->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->date('business_date')->nullable();
            $t->string('currency', 8)->nullable();
            $t->unsignedInteger('orders')->default(0);
            $t->bigInteger('sales_cents')->default(0);
            $t->bigInteger('cash_expected_cents')->nullable();
            $t->bigInteger('cash_counted_cents')->nullable();
            $t->bigInteger('cash_variance_cents')->nullable();
            $t->json('report');                                       // the full frozen report as the till printed it
            $t->timestamps();
            $t->unique(['site_id', 'pos_shift_id', 'mode']);
            $t->index(['site_id', 'business_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_z_reports');
    }
};
