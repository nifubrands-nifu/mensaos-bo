<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Loyalty, second slice: money wallets (deposit and allowance programs) with an append-only ledger, holds and offline overdraft exceptions;
 * combos and what they allocated; customer categories; guest messaging (SMS, WhatsApp, push, webhooks) and e-receipts; chains.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('loyalty_chains') || Schema::create('loyalty_chains', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80)->unique();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::hasColumn('sites', 'chain_id') || Schema::table('sites', fn (Blueprint $t) => $t->unsignedBigInteger('chain_id')->nullable()->index());
        Schema::hasColumn('loyalty_campaigns', 'chain_id') || Schema::table('loyalty_campaigns', fn (Blueprint $t) => $t->unsignedBigInteger('chain_id')->nullable()->index());

        Schema::hasTable('wallet_programs') || Schema::create('wallet_programs', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name', 100);
            $t->string('type', 10);                                   // deposit | limit
            $t->string('status', 10)->default('active');              // active | paused | archived
            $t->unsignedBigInteger('chain_id')->nullable()->index();
            $t->json('site_ids')->nullable();                         // null = every store of the chain (or of the business)
            $t->string('currency', 3);
            $t->bigInteger('allowance_cents')->default(0);            // limit programs: issued each period
            $t->string('period', 10)->nullable();                     // daily | weekly | monthly
            $t->boolean('carry')->default(false);                     // unused allowance carries over
            $t->bigInteger('min_topup_cents')->default(0);
            $t->bigInteger('max_balance_cents')->nullable();
            $t->decimal('topup_bonus_percent', 5, 2)->default(0);
            $t->string('offline_mode', 10)->default('none');          // none | cached | fixed | unlimited
            $t->bigInteger('offline_max_cents')->nullable();
            $t->unsignedSmallInteger('offline_grace_hours')->default(24);
            $t->json('eligible')->nullable();                         // {skus:[], categories:[], windows:[{days:[1..7], from, to}]}
            $t->bigInteger('per_order_cap_cents')->nullable();
            $t->unsignedSmallInteger('priority')->default(100);
            $t->boolean('allow_hold')->default(false);
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::hasTable('wallet_accounts') || Schema::create('wallet_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('program_id')->constrained('wallet_programs');
            $t->foreignId('customer_id')->constrained('customers');
            $t->string('status', 10)->default('active');              // active | frozen | closed
            $t->text('offline_secret')->nullable();                   // encrypted; lets a till check the guest's offline code
            $t->date('period_start')->nullable();
            $t->timestamps();
            $t->unique(['program_id', 'customer_id']);
        });
        Schema::hasTable('wallet_ledger') || Schema::create('wallet_ledger', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('wallet_accounts');
            $t->string('type', 14);                                   // topup bonus allowance reset spend reversal refund adjust expiry
            $t->bigInteger('amount_cents');                           // signed; never edited
            $t->unsignedBigInteger('site_id')->nullable()->index();
            $t->string('order_ref', 60)->nullable()->index();
            $t->string('source_key', 120)->unique();                  // the same event is never booked twice
            $t->string('edge_id', 60)->nullable();
            $t->boolean('provisional')->default(false);              // an offline spend not yet reconciled
            $t->boolean('offline')->default(false);
            $t->unsignedBigInteger('reverses_id')->nullable()->index();
            $t->unsignedBigInteger('hold_id')->nullable();
            $t->string('reference', 60)->nullable();
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::hasTable('wallet_holds') || Schema::create('wallet_holds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('wallet_accounts');
            $t->string('hold_ref', 40)->unique();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('order_ref', 60)->nullable();
            $t->bigInteger('amount_cents');
            $t->string('state', 10)->default('held');                // held | captured | released | expired
            $t->timestamp('expires_at');
            $t->timestamp('captured_at')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->timestamps();
        });
        Schema::hasTable('wallet_exceptions') || Schema::create('wallet_exceptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('wallet_accounts');
            $t->string('kind', 30);                                  // NEGATIVE_BALANCE OFFLINE_OVER_LIMIT GRACE_EXCEEDED
            $t->string('detail', 255)->nullable();
            $t->unsignedBigInteger('ledger_id')->nullable();
            $t->string('status', 10)->default('open');               // open | resolved
            $t->unsignedBigInteger('resolved_by')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::hasTable('combos') || Schema::create('combos', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name', 100);
            $t->string('status', 10)->default('draft');
            $t->unsignedInteger('version')->default(1);
            $t->unsignedSmallInteger('priority')->default(100);
            $t->bigInteger('price_cents');
            $t->json('groups');                                      // [{name, skus[], categories[], qty}]
            $t->unsignedSmallInteger('max_per_order')->default(1);
            $t->boolean('auto')->default(false);                     // the till may assemble it without a guest
            $t->json('order_types')->nullable();
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->json('site_ids')->nullable();
            $t->unsignedBigInteger('chain_id')->nullable()->index();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::hasTable('combo_versions') || Schema::create('combo_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('combo_id')->constrained('combos')->cascadeOnDelete();
            $t->unsignedInteger('version');
            $t->string('name', 100);
            $t->json('definition');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['combo_id', 'version']);
        });
        Schema::hasTable('combo_allocations') || Schema::create('combo_allocations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('pos_order_id');
            $t->foreignId('combo_id')->constrained('combos');
            $t->unsignedInteger('version');
            $t->unsignedSmallInteger('times');
            $t->bigInteger('original_cents');
            $t->bigInteger('package_cents');
            $t->bigInteger('saving_cents');
            $t->json('allocations');                                 // which line units went to which group, so it can be reversed and audited
            $t->string('status', 10)->default('applied');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['site_id', 'pos_order_id', 'combo_id']);
        });

        Schema::hasTable('customer_categories') || Schema::create('customer_categories', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name', 80);
            $t->string('exclusive_group', 30)->nullable();           // one category of a group at a time (ranks)
            $t->timestamps();
        });
        Schema::hasTable('customer_category_members') || Schema::create('customer_category_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained('customers');
            $t->foreignId('category_id')->constrained('customer_categories');
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->string('source', 12)->default('manual');             // manual | campaign
            $t->unsignedBigInteger('campaign_id')->nullable();
            $t->string('reason', 200)->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['customer_id', 'category_id']);
        });

        Schema::hasTable('message_templates') || Schema::create('message_templates', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('channel', 10);                               // sms | whatsapp | push
            $t->string('subject', 100)->nullable();
            $t->text('body');
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::hasTable('outbound_messages') || Schema::create('outbound_messages', function (Blueprint $t) {
            $t->id();
            $t->string('channel', 10)->index();                      // sms | whatsapp | push
            $t->unsignedBigInteger('customer_id')->nullable()->index();
            $t->unsignedBigInteger('site_id')->nullable()->index();
            $t->string('kind', 30);                                  // eceipt campaign topup balance reminder ...
            $t->string('to', 80)->nullable();
            $t->string('subject', 100)->nullable();
            $t->text('body');
            $t->json('params')->nullable();                          // WhatsApp template parameters
            $t->string('template', 60)->nullable();
            $t->string('dedupe_key', 120)->unique();                 // a retry never sends twice
            $t->string('status', 12)->default('queued')->index();    // queued sent failed unknown suppressed
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->string('provider_ref', 100)->nullable();
            $t->unsignedInteger('cost_milli')->default(0);           // provider cost in thousandths of the currency, when the provider says
            $t->string('last_error', 255)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
        });
        Schema::hasTable('message_suppressions') || Schema::create('message_suppressions', function (Blueprint $t) {
            $t->id();
            $t->string('channel', 10);
            $t->string('address', 80);
            $t->string('reason', 100)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['channel', 'address']);
        });
        Schema::hasTable('webhook_subscriptions') || Schema::create('webhook_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('url', 300);
            $t->text('secret');                                      // encrypted; signs every request
            $t->json('events');                                      // ['*'] or a list of event names
            $t->boolean('active')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::hasTable('webhook_deliveries') || Schema::create('webhook_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('subscription_id')->constrained('webhook_subscriptions')->cascadeOnDelete();
            $t->string('event', 40);
            $t->string('dedupe_key', 120);
            $t->json('payload');
            $t->string('status', 10)->default('queued')->index();   // queued ok failed
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->unsignedSmallInteger('response_code')->nullable();
            $t->string('last_error', 255)->nullable();
            $t->timestamps();
            $t->unique(['subscription_id', 'dedupe_key']);
        });
        Schema::hasTable('member_push_subscriptions') || Schema::create('member_push_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained('customers');
            $t->string('endpoint_hash', 64)->unique();
            $t->text('subscription');                                // encrypted
            $t->timestamps();
        });
        Schema::hasTable('eceipt_tokens') || Schema::create('eceipt_tokens', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sale_id')->index();
            $t->string('token_hash', 64)->unique();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['eceipt_tokens', 'member_push_subscriptions', 'webhook_deliveries', 'webhook_subscriptions', 'message_suppressions', 'outbound_messages', 'message_templates', 'customer_category_members', 'customer_categories',
            'combo_allocations', 'combo_versions', 'combos', 'wallet_exceptions', 'wallet_holds', 'wallet_ledger', 'wallet_accounts', 'wallet_programs', 'loyalty_chains'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
