<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_codes', function (Blueprint $t) {                 // one-time sign-in codes sent by email; only a keyed hash is kept
            $t->id();
            $t->string('email', 190)->index();
            $t->string('code_hash', 64);
            $t->string('name_hint', 120)->nullable();                           // what a new member typed as their name
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('member_tokens', function (Blueprint $t) {               // one device of one customer
            $t->id();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->string('token_hash', 64)->unique();
            $t->string('device_name', 60)->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_tokens');
        Schema::dropIfExists('member_codes');
    }
};
