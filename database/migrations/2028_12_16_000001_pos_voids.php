<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('pos_voids') || Schema::create('pos_voids', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('pos_ref', 60);
            $t->string('scope', 6)->default('item');          // item | order
            $t->unsignedBigInteger('pos_order_id')->nullable();
            $t->string('order_type', 30)->nullable();
            $t->string('table_label', 40)->nullable();
            $t->string('item', 160);
            $t->string('sku', 60)->nullable();
            $t->decimal('qty', 10, 3)->default(1);
            $t->bigInteger('value_cents')->default(0);
            $t->string('reason_code', 40)->nullable();
            $t->string('reason', 160)->nullable();
            $t->string('comment', 255)->nullable();
            $t->string('voided_by', 100)->nullable();
            $t->string('authorized_by', 100)->nullable();
            $t->string('posted_by', 100)->nullable();
            $t->string('stock_effect', 120)->nullable();
            $t->boolean('writes_off')->default(false);
            $t->string('bearer_type', 10)->default('house');
            $t->string('bearer', 100)->nullable();
            $t->string('currency', 10)->nullable();
            $t->date('business_date')->nullable()->index();
            $t->timestamp('posted_at')->nullable();
            $t->timestamp('voided_at')->nullable();
            $t->unique(['site_id', 'pos_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_voids');
    }
};
