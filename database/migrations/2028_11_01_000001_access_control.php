<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Access control: designations (what a role is), their grants, per-person extra designations and overrides, access reviews. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('designations')) {
            Schema::create('designations', function (Blueprint $t) {
                $t->id();
                $t->string('code', 40)->unique();           // equals users.role
                $t->string('name', 80);
                $t->string('description', 255)->nullable();
                $t->boolean('is_system')->default(false);    // seeded from the built-in roles; can be reset to its template
                $t->boolean('is_protected')->default(false); // owner: always everything, cannot be edited or switched off
                $t->boolean('is_active')->default(true);
                $t->unsignedInteger('version')->default(1);
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('designation_permissions')) {
            Schema::create('designation_permissions', function (Blueprint $t) {
                $t->id();
                $t->foreignId('designation_id')->constrained('designations')->cascadeOnDelete();
                $t->string('permission', 60);
                $t->string('effect', 8)->default('allow');   // allow | deny
                $t->json('conditions')->nullable();          // {days:[1..7], from:'HH:MM', to:'HH:MM'}
                $t->timestamps();
                $t->unique(['designation_id', 'permission']);
            });
        }
        if (! Schema::hasTable('user_designations')) {
            Schema::create('user_designations', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->foreignId('designation_id')->constrained('designations')->cascadeOnDelete();
                $t->date('valid_from')->nullable();
                $t->date('valid_to')->nullable();
                $t->json('site_ids')->nullable();            // null = wherever the person works
                $t->string('reason', 255)->nullable();
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamps();
                $t->unique(['user_id', 'designation_id']);
            });
        }
        if (! Schema::hasTable('user_permissions')) {
            Schema::create('user_permissions', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->string('permission', 60);
                $t->string('effect', 8);                     // allow | deny
                $t->string('status', 10)->default('active'); // active | pending | rejected (critical allows need a second person)
                $t->string('reason', 255);
                $t->timestamp('expires_at')->nullable();
                $t->json('site_ids')->nullable();
                $t->json('conditions')->nullable();
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('decided_at')->nullable();
                $t->timestamps();
                $t->unique(['user_id', 'permission']);
            });
        }
        if (! Schema::hasTable('access_reviews')) {
            Schema::create('access_reviews', function (Blueprint $t) {
                $t->id();
                $t->string('name', 120);
                $t->string('status', 10)->default('open');   // open | closed
                $t->text('notes')->nullable();
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('closed_at')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('access_review_items')) {
            Schema::create('access_review_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('access_review_id')->constrained('access_reviews')->cascadeOnDelete();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->json('snapshot')->nullable();
                $t->string('decision', 10)->default('pending'); // pending | keep | revoke
                $t->string('note', 255)->nullable();
                $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('decided_at')->nullable();
                $t->timestamps();
                $t->unique(['access_review_id', 'user_id']);
            });
        }

        // Seed one designation per built-in role (idempotent).
        $names = ['owner' => 'Owner', 'manager' => 'Manager', 'configurator' => 'Configurator', 'accountant' => 'Accountant', 'hr' => 'HR', 'payroll' => 'Payroll', 'storekeeper' => 'Storekeeper', 'viewer' => 'Viewer', 'staff' => 'Staff (phone app only)', 'support' => 'MensaOS support'];
        $now = now();
        foreach ((array) config('backoffice.roles', []) as $code => $perms) {
            $d = DB::table('designations')->where('code', $code)->first();
            $id = $d?->id ?? DB::table('designations')->insertGetId(['code' => $code, 'name' => $names[$code] ?? ucfirst($code), 'is_system' => true, 'is_protected' => $code === 'owner', 'is_active' => true, 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
            if ($d) {
                continue;
            }
            $all = array_keys((array) config('backoffice.permissions', []));
            foreach (in_array('*', $perms, true) ? $all : $perms as $p) {
                DB::table('designation_permissions')->insertOrIgnore(['designation_id' => $id, 'permission' => $p, 'effect' => 'allow', 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        foreach (['access_review_items', 'access_reviews', 'user_permissions', 'user_designations', 'designation_permissions', 'designations'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
