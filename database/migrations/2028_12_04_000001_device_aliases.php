<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A till's own code for a device that Back Office already holds under another code (the same printer added on two tills).
        Schema::create('device_aliases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('alias', 40);
            $t->string('code', 40);
            $t->timestamps();
            $t->unique(['site_id', 'alias']);
        });
        // Test prints and other commands Back Office asks a till to run on one of its devices; the till reports the result.
        Schema::create('device_commands', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('device_code', 40);
            $t->string('terminal', 40)->nullable();      // the till that must run it (the device's own till, else any)
            $t->string('command', 20)->default('test');
            $t->string('status', 12)->default('pending'); // pending, done, failed
            $t->text('result')->nullable();
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['site_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_commands');
        Schema::dropIfExists('device_aliases');
    }
};
