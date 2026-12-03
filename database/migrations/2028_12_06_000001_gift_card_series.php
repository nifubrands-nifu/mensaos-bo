<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gift_cards', function (Blueprint $t) {
            $t->string('series', 20)->nullable()->after('number');
            $t->index('series');
        });
        Schema::create('loyalty_periodic_runs', function (Blueprint $t) {     // one row per campaign, version, guest and day: the key that stops a double top-up
            $t->id();
            $t->string('run_key', 120)->unique();
            $t->foreignId('campaign_id')->constrained('loyalty_campaigns')->cascadeOnDelete();
            $t->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $t->string('action', 20);
            $t->string('status', 10)->default('done');                          // done, failed
            $t->unsignedTinyInteger('attempts')->default(1);
            $t->string('error', 255)->nullable();
            $t->timestamps();
        });
        Schema::create('birthday_reminders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete()->unique();
            $t->boolean('enabled')->default(false);
            $t->unsignedTinyInteger('interval_days')->default(7);             // how often the list is sent, 1 to 45 days
            $t->unsignedTinyInteger('days_ahead')->default(7);                // birthdays falling in the next N days
            $t->string('recipient', 160)->nullable();                         // email address
            $t->date('next_on')->nullable();
            $t->timestamps();
        });
        Schema::create('customer_assist_codes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('phone', 32);
            $t->string('code_hash', 100);
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
            $t->index(['site_id', 'phone']);
        });
        Schema::create('user_mfa', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete()->unique();
            $t->text('secret');                                                // encrypted
            $t->timestamp('confirmed_at')->nullable();
            $t->unsignedBigInteger('last_step')->default(0);                   // blocks reuse of a code
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['user_mfa', 'customer_assist_codes', 'birthday_reminders', 'loyalty_periodic_runs'] as $x) {
            Schema::dropIfExists($x);
        }
        Schema::table('gift_cards', function (Blueprint $t) {
            $t->dropIndex(['series']);
            $t->dropColumn('series');
        });
    }
};
