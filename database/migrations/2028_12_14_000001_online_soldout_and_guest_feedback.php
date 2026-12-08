<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Items an outlet cannot prepare right now. 'pos' rows are the till's own out-of-stock list (replaced on every sync); 'bo' rows are set here.
        Schema::create('online_soldout', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('sku', 60);
            $t->string('source', 4)->default('bo');
            $t->string('note', 120)->nullable();
            $t->unsignedBigInteger('set_by')->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'sku', 'source']);
        });

        Schema::create('feedback_forms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();   // null = one form for every outlet (the guest picks, or the link names it)
            $t->string('name', 120);
            $t->string('slug', 60)->unique();
            $t->boolean('is_active')->default(true);
            $t->string('title', 140)->nullable();
            $t->text('intro')->nullable();
            $t->text('thank_you')->nullable();
            $t->json('aspects');                 // [{key,label}] the things a guest rates one by one
            $t->boolean('ask_comment')->default(true);
            $t->boolean('ask_contact')->default(true);
            $t->boolean('ask_recommend')->default(true);   // "how likely are you to recommend us" 0-10
            $t->string('color', 9)->nullable();
            $t->string('review_url', 300)->nullable();      // happy guests are offered this (Google, TripAdvisor…)
            $t->unsignedTinyInteger('review_from')->default(5);
            $t->timestamps();
        });

        Schema::create('feedback_responses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('form_id')->constrained('feedback_forms')->cascadeOnDelete();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('customer_id')->nullable()->index();
            $t->unsignedTinyInteger('overall');            // 1-5
            $t->unsignedTinyInteger('recommend')->nullable();   // 0-10
            $t->json('ratings')->nullable();               // {aspect key: 1-5}
            $t->text('comment')->nullable();
            $t->string('name', 100)->nullable();
            $t->string('email', 190)->nullable();
            $t->string('phone', 30)->nullable();
            $t->boolean('may_contact')->default(false);
            $t->string('source', 20)->default('link');     // qr | link | embed | order
            $t->string('visit_ref', 40)->nullable();       // an online order number, when the link came from one
            $t->string('status', 10)->default('new');      // new | seen | resolved
            $t->text('reply')->nullable();
            $t->unsignedBigInteger('handled_by')->nullable();
            $t->timestamp('handled_at')->nullable();
            $t->string('ip_hash', 40)->nullable();
            $t->timestamps();
            $t->index(['site_id', 'created_at']);
            $t->index(['form_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedback_responses');
        Schema::dropIfExists('feedback_forms');
        Schema::dropIfExists('online_soldout');
    }
};
