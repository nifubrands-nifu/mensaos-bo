<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('username', 40)->nullable()->unique();
            $t->boolean('bo_access')->default(true);                 // may sign in to the Back Office
            $t->boolean('pos_access')->default(false);               // may sign in at the tills
            $t->boolean('pos_login')->default(false);                // may also sign in at the till with username and password (the default Admin)
            $t->string('pos_pin_hash')->nullable();
            $t->string('pos_pin_lookup', 64)->nullable()->index();   // keeps a PIN unique across everyone who signs in at a till
            $t->foreignId('pos_role_template_id')->nullable();
        });
        Schema::table('sites', function (Blueprint $t) {
            $t->timestamp('force_sync_requested_at')->nullable();
        });
        Schema::table('terminals', function (Blueprint $t) {
            $t->timestamp('last_pull_at')->nullable();
            $t->timestamp('last_push_at')->nullable();
            $t->string('last_error', 250)->nullable();
            $t->string('ip', 45)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('terminals', fn (Blueprint $t) => $t->dropColumn(['last_pull_at', 'last_push_at', 'last_error', 'ip']));
        Schema::table('sites', fn (Blueprint $t) => $t->dropColumn('force_sync_requested_at'));
        Schema::table('users', function (Blueprint $t) {
            $t->dropUnique(['username']);
            $t->dropIndex(['pos_pin_lookup']);
            $t->dropColumn(['username', 'bo_access', 'pos_access', 'pos_login', 'pos_pin_hash', 'pos_pin_lookup', 'pos_role_template_id']);
        });
    }
};
