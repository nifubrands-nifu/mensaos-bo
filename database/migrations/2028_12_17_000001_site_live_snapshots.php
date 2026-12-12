<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('site_live_snapshots') || Schema::create('site_live_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete()->unique();
            $t->string('terminal', 40)->nullable();
            $t->longText('payload');                  // the till's live picture (Smart Control); replaced on every change
            $t->timestamp('received_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_live_snapshots');
    }
};
