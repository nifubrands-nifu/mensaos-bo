<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Smart Ops: the latest live floor snapshot of each till, and the sensitive operations the tills report. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('smart_ops_snapshots') || Schema::create('smart_ops_snapshots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('terminal', 40);
            $t->longText('payload');
            $t->timestamp('captured_at')->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'terminal']);
        });
        Schema::hasTable('smart_ops_events') || Schema::create('smart_ops_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('terminal', 40)->nullable();
            $t->unsignedBigInteger('pos_audit_id');
            $t->string('kind', 30);
            $t->string('severity', 10);
            $t->string('title', 120);
            $t->unsignedBigInteger('pos_order_id')->nullable();
            $t->string('place', 60)->nullable();
            $t->string('waiter', 120)->nullable();
            $t->string('actor', 120)->nullable();
            $t->string('authorised_by', 120)->nullable();
            $t->string('reason', 255)->nullable();
            $t->bigInteger('amount_cents')->nullable();
            $t->string('detail', 500)->nullable();
            $t->timestamp('occurred_at');
            $t->date('business_date')->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'pos_audit_id']);
            $t->index(['site_id', 'occurred_at']);
            $t->index(['kind', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smart_ops_events');
        Schema::dropIfExists('smart_ops_snapshots');
    }
};
