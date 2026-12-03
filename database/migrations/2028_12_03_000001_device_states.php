<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What each till last said about each device (online, offline, error). Kept apart from the device's settings so a status change never makes a new package. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('device_states') || Schema::create('device_states', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('site_id')->index();
            $t->string('code', 40);
            $t->string('terminal', 40)->nullable();
            $t->string('status', 16)->default('unknown');
            $t->string('message', 250)->nullable();
            $t->timestamp('reported_at')->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_states');
    }
};
