<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the tills now also sync for the reports: tips, write-offs (staff meals are the ones put on an employee), chef production, fiscal receipts. Expand only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('tips') || Schema::create('tips', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('pos_tip_id');
            $t->unsignedBigInteger('pos_order_id')->nullable()->index();
            $t->string('kind', 10)->default('tip');                 // tip | charity
            $t->string('method', 30)->nullable();
            $t->string('tender_label', 80)->nullable();
            $t->bigInteger('amount_cents')->default(0);
            $t->string('currency', 10)->nullable();
            $t->unsignedBigInteger('pos_shift_id')->nullable();
            $t->string('waiter', 100)->nullable();
            $t->string('recorded_by', 100)->nullable();
            $t->timestamp('occurred_at')->nullable()->index();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason', 200)->nullable();
            $t->unique(['site_id', 'pos_tip_id']);
        });
        Schema::hasTable('pos_write_offs') || Schema::create('pos_write_offs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('pos_ref', 60);                              // the till's event identity of this line
            $t->unsignedBigInteger('pos_order_id')->nullable();
            $t->string('source', 14)->default('deleted');           // deleted | complimentary
            $t->string('item', 160);
            $t->string('sku', 60)->nullable();
            $t->string('category', 80)->nullable();
            $t->decimal('qty', 10, 3)->default(1);
            $t->bigInteger('value_cents')->default(0);
            $t->string('reason', 120)->nullable();
            $t->string('comment', 255)->nullable();
            $t->string('bearer_type', 10)->default('house');        // house | waiter | employee
            $t->string('bearer', 100)->nullable();
            $t->string('by', 100)->nullable();
            $t->string('order_type', 30)->nullable();
            $t->string('currency', 10)->nullable();
            $t->date('business_date')->nullable()->index();
            $t->timestamp('occurred_at')->nullable();
            $t->unique(['site_id', 'pos_ref']);
        });
        Schema::hasTable('chef_productions') || Schema::create('chef_productions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('pos_line_id');
            $t->unsignedBigInteger('pos_order_id')->nullable();
            $t->string('chef', 100);
            $t->string('chef_code', 40)->nullable();
            $t->string('item', 160);
            $t->decimal('qty', 10, 3)->default(1);
            $t->timestamp('cooking_at')->nullable();
            $t->timestamp('ready_at')->nullable()->index();
            $t->date('business_date')->nullable()->index();
            $t->unique(['site_id', 'pos_line_id']);
        });
        Schema::hasTable('fiscal_receipts') || Schema::create('fiscal_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('pos_receipt_id');
            $t->unsignedBigInteger('pos_order_id')->nullable()->index();
            $t->string('plugin_id', 60)->nullable();
            $t->string('status', 12)->default('pending');
            $t->unsignedInteger('attempts')->default(0);
            $t->string('reference', 120)->nullable();
            $t->string('error', 255)->nullable();
            $t->timestamp('created_pos_at')->nullable()->index();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('updated_pos_at')->nullable();
            $t->date('business_date')->nullable()->index();
            $t->unique(['site_id', 'pos_receipt_id']);
        });
    }

    public function down(): void
    {
        foreach (['fiscal_receipts', 'chef_productions', 'pos_write_offs', 'tips'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
