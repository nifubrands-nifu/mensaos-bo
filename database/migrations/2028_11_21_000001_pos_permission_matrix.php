<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Till permission matrix: a role can explicitly forbid a permission (not just leave it out), a person can carry their own allow/deny
 * on top of their role, and the Owner role exists from the start holding every till permission.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_role_templates')) {
            Schema::table('pos_role_templates', function (Blueprint $t) {
                Schema::hasColumn('pos_role_templates', 'denied') || $t->json('denied')->nullable();
                Schema::hasColumn('pos_role_templates', 'is_system') || $t->boolean('is_system')->default(false);
            });
        }
        if (! Schema::hasTable('pos_permission_overrides')) {
            Schema::create('pos_permission_overrides', function (Blueprint $t) {
                $t->id();
                $t->string('subject_type', 10);                 // employee | user
                $t->unsignedBigInteger('subject_id');
                $t->string('code', 40);
                $t->string('effect', 5);                        // allow | deny (no row = follow the role)
                $t->timestamps();
                $t->unique(['subject_type', 'subject_id', 'code'], 'pos_override_unique');
            });
        }
        if (Schema::hasTable('pos_role_templates')) {
            \App\Services\PosPermissions::ensureOwner();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_permission_overrides');
    }
};
