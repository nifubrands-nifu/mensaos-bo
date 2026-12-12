<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_devices', function (Blueprint $t) {
            $t->id();
            $t->string('app', 12);                          // stock | owner | staff (the employee app) | control (Smart Control)
            $t->string('name', 80);
            $t->string('code_hash', 64)->nullable()->index();   // the one-time setup code, hashed; cleared once the device registers
            $t->timestamp('code_expires_at')->nullable();
            $t->string('device_hash', 64)->nullable()->unique(); // the device's own token, hashed
            $t->timestamp('registered_at')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->string('last_ip', 45)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->index(['app', 'revoked_at']);
        });
        Schema::table('user_tokens', function (Blueprint $t) {
            $t->unsignedBigInteger('app_device_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('user_tokens', fn (Blueprint $t) => $t->dropColumn('app_device_id'));
        Schema::dropIfExists('app_devices');
    }
};
