<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One-time codes a restaurant types into the desktop POS during setup. Only the hash is kept.
        Schema::create('activation_codes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('code_hash', 64)->unique();
            $t->string('code_hint', 8);
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->string('used_by_terminal', 40)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activation_codes');
    }
};
