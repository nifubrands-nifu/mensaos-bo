<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->string('email', 150)->unique();
            $t->string('password');
            $t->string('role', 30)->default('viewer');
            $t->boolean('all_sites')->default(false);
            $t->boolean('is_active')->default(true);
            $t->rememberToken();
            $t->timestamps();
        });
        Schema::create('password_reset_tokens', function (Blueprint $t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('sites', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name', 100);
            $t->string('timezone', 60)->default('UTC');
            $t->string('currency', 10)->default('KES');
            $t->boolean('is_active')->default(true);
            $t->string('token_hash', 64)->nullable()->unique();      // sha256 of the site token; the token itself is shown once
            $t->string('token_hint', 12)->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->unsignedInteger('active_version')->nullable();       // config version the site last reported applying
            $t->string('app_version', 40)->nullable();
            $t->timestamps();
        });
        Schema::create('site_user', function (Blueprint $t) {
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->primary(['site_id', 'user_id']);
        });
        Schema::create('terminals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('code', 40);
            $t->timestamp('last_seen_at')->nullable();
            $t->unsignedInteger('active_version')->nullable();
            $t->string('app_version', 40)->nullable();
            $t->unsignedInteger('pending_events')->default(0);
            $t->timestamps();
            $t->unique(['site_id', 'code']);
        });

        Schema::create('settings', function (Blueprint $t) {
            $t->string('key', 60)->primary();
            $t->text('value')->nullable();
        });

        // Append-only. The model refuses update and delete.
        Schema::create('audit_log', function (Blueprint $t) {
            $t->id();
            $t->foreignId('actor_user_id')->nullable();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('action', 60)->index();
            $t->string('entity_type', 40)->nullable();
            $t->string('entity_id', 60)->nullable();
            $t->json('before_json')->nullable();
            $t->json('after_json')->nullable();
            $t->string('reason', 255)->nullable();
            $t->string('correlation_id', 40)->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });

        // Draft configuration. One table for every Sale Manager entity (see config/entities.php).
        Schema::create('config_entries', function (Blueprint $t) {
            $t->id();
            $t->string('entity', 30);
            $t->string('code', 80);
            $t->string('name', 120);
            $t->json('data')->nullable();
            $t->json('site_ids')->nullable();                         // null/empty = every site
            $t->boolean('is_active')->default(true);
            $t->timestamp('effective_from')->nullable();
            $t->timestamp('effective_to')->nullable();
            $t->unsignedInteger('revision')->default(1);              // optimistic concurrency for edits
            $t->foreignId('created_by')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['entity', 'code']);
        });

        // Immutable once published. `payload` is the whole configuration at that moment, keyed by entity.
        Schema::create('config_packages', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('version')->unique();
            $t->string('status', 20)->default('draft');               // draft | approved | published | superseded
            $t->string('notes', 255)->nullable();
            $t->json('payload');
            $t->string('checksum', 64);
            $t->unsignedBigInteger('rollback_of')->nullable();        // version this package restores, when it is a rollback
            $t->foreignId('created_by')->nullable();
            $t->foreignId('approved_by')->nullable();
            $t->foreignId('published_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
        Schema::create('package_acks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('package_id')->constrained('config_packages')->cascadeOnDelete();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('terminal_code', 40)->default('');
            $t->string('result', 12);                                 // applied | failed
            $t->string('error', 255)->nullable();
            $t->timestamp('applied_at')->nullable();
            $t->timestamps();
            $t->unique(['package_id', 'site_id', 'terminal_code']);
        });

        // What the POS sent. event_id is the POS's own stable id, so a retry never duplicates anything.
        Schema::create('pos_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('event_id', 80);
            $t->string('type', 40)->index();
            $t->string('terminal_code', 40)->default('');
            $t->timestamp('occurred_at');
            $t->json('payload');
            $t->string('status', 12)->default('processed');           // processed | ignored | failed
            $t->string('error', 255)->nullable();
            $t->timestamp('received_at')->useCurrent();
            $t->unique(['site_id', 'event_id']);
        });

        // Read projections built from the events. Money is integer minor units.
        Schema::create('sales', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('pos_order_id');
            $t->string('order_type', 30)->nullable();
            $t->string('status', 12)->default('closed');              // closed | voided
            $t->string('waiter', 100)->nullable();
            $t->string('table_label', 40)->nullable();
            $t->string('terminal_code', 40)->nullable();
            $t->unsignedBigInteger('pos_shift_id')->nullable();
            $t->unsignedInteger('guests')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('closed_at')->nullable()->index();
            $t->date('business_date')->nullable()->index();           // closed_at in the site's timezone
            $t->string('currency', 10)->nullable();
            $t->bigInteger('subtotal_cents')->default(0);
            $t->bigInteger('discount_cents')->default(0);
            $t->bigInteger('fee_cents')->default(0);
            $t->bigInteger('tax_cents')->default(0);
            $t->bigInteger('total_cents')->default(0);
            $t->bigInteger('paid_cents')->default(0);
            $t->bigInteger('refunded_cents')->default(0);
            $t->unsignedInteger('config_version')->nullable();
            $t->string('void_reason', 120)->nullable();
            $t->json('lines')->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'pos_order_id']);
        });
        Schema::create('sale_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('pos_payment_id');
            $t->unsignedBigInteger('pos_order_id')->index();
            $t->string('method', 30)->nullable();
            $t->string('tender_label', 80)->nullable();
            $t->bigInteger('amount_cents');
            $t->bigInteger('refunded_cents')->default(0);
            $t->unsignedBigInteger('pos_shift_id')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->unique(['site_id', 'pos_payment_id']);
        });
        Schema::create('shifts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('pos_shift_id');
            $t->string('cashier', 100)->nullable();
            $t->string('status', 10)->default('open');
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('closed_at')->nullable()->index();
            $t->bigInteger('opening_cents')->default(0);
            $t->bigInteger('expected_cents')->nullable();
            $t->bigInteger('counted_cents')->nullable();
            $t->bigInteger('variance_cents')->nullable();
            $t->string('open_note', 250)->nullable();
            $t->string('close_note', 250)->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'pos_shift_id']);
        });
        Schema::create('cash_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('pos_movement_id');
            $t->unsignedBigInteger('pos_shift_id')->nullable()->index();
            $t->string('type', 20);
            $t->bigInteger('amount_cents')->default(0);
            $t->string('reason', 250)->nullable();
            $t->timestamp('occurred_at')->nullable();
            $t->unique(['site_id', 'pos_movement_id']);
        });
    }

    public function down(): void
    {
        foreach (['cash_movements', 'shifts', 'sale_payments', 'sales', 'pos_events', 'package_acks', 'config_packages', 'config_entries', 'audit_log', 'settings', 'terminals', 'site_user', 'sites', 'password_reset_tokens', 'users'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
