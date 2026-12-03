<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Loyalty enhancement: store branding for the guest app, app identity tokens, and the campaign engine (versioned campaigns and what they did). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('store_brands') || Schema::create('store_brands', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->unique()->constrained()->cascadeOnDelete();
            $t->boolean('published')->default(false);
            $t->string('display_name', 80)->nullable();
            $t->string('tagline', 140)->nullable();
            $t->string('welcome_text', 400)->nullable();
            $t->string('primary_color', 7)->default('#072D59');
            $t->string('accent_color', 7)->default('#FD6E88');
            $t->longText('logo_data')->nullable();          // base64, png/jpeg/webp only (checked by content)
            $t->string('logo_mime', 20)->nullable();
            $t->longText('hero_data')->nullable();
            $t->string('hero_mime', 20)->nullable();
            $t->unsignedInteger('version')->default(1);     // changes with the pictures, so phones fetch the new ones
            $t->timestamps();
        });
        Schema::hasTable('member_identity_tokens') || Schema::create('member_identity_tokens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->string('token_hash', 64)->unique();         // only a keyed hash is kept; the token itself lives in the app for under two minutes
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('issued_at');
            $t->timestamp('expires_at');
            $t->timestamp('consumed_at')->nullable();
            $t->foreignId('consumed_site_id')->nullable()->constrained('sites')->nullOnDelete();
            $t->string('consumed_ref', 60)->nullable();
            $t->index(['customer_id', 'issued_at']);
        });
        Schema::hasTable('loyalty_campaigns') || Schema::create('loyalty_campaigns', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name', 100);
            $t->string('description', 400)->nullable();     // shown to the guest in the app
            $t->string('status', 10)->default('draft');     // draft, active, paused, archived
            $t->unsignedInteger('version')->default(1);
            $t->integer('priority')->default(100);          // lower runs first
            $t->string('stack_group', 30)->nullable();      // only the first campaign of a group applies to one order
            $t->boolean('exclusive')->default(false);       // when it applies, nothing after it does
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->json('site_ids')->nullable();               // null = every store
            $t->json('definition');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['status', 'priority']);
        });
        Schema::hasTable('loyalty_campaign_versions') || Schema::create('loyalty_campaign_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('campaign_id')->constrained('loyalty_campaigns')->cascadeOnDelete();
            $t->unsignedInteger('version');
            $t->string('name', 100);
            $t->json('definition');                         // immutable: an order is judged by the version it was quoted on
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['campaign_id', 'version']);
        });
        Schema::hasTable('loyalty_campaign_runs') || Schema::create('loyalty_campaign_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('pos_order_id');
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('campaign_id')->constrained('loyalty_campaigns')->cascadeOnDelete();
            $t->unsignedInteger('version');
            $t->string('status', 10)->default('applied');   // applied, reversed
            $t->bigInteger('discount_cents')->default(0);
            $t->integer('bonus_points')->default(0);
            $t->json('outcome')->nullable();
            $t->timestamp('applied_at')->useCurrent();
            $t->timestamp('reversed_at')->nullable();
            $t->unique(['site_id', 'pos_order_id', 'campaign_id']);
            $t->index(['campaign_id', 'status']);
        });
        if (Schema::hasTable('customers') && ! Schema::hasColumn('customers', 'birthday')) {
            Schema::table('customers', fn (Blueprint $t) => $t->date('birthday')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['loyalty_campaign_runs', 'loyalty_campaign_versions', 'loyalty_campaigns', 'member_identity_tokens', 'store_brands'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
