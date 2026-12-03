<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $t) {
            $t->string('source', 10)->default('staff');                  // staff, online, pos
            $t->string('email', 120)->nullable();
            $t->timestamp('arrived_at')->nullable();                     // the guest is at the host stand (set by the POS host screen)
            $t->char('manage_token_hash', 64)->nullable();               // sha256 of the secret in the guest's own link
            $t->string('pos_ref', 40)->nullable();                       // the till's own id for a reservation made there
            $t->unique(['site_id', 'pos_ref']);
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $t) {
            $t->dropUnique(['site_id', 'pos_ref']);
            $t->dropColumn(['source', 'email', 'arrived_at', 'manage_token_hash', 'pos_ref']);
        });
    }
};
