<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 7: integrations (with encrypted, versioned secrets), their job log, and backup records. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integrations', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('adapter', 40);                      // key in IntegrationCatalog
            $t->string('name', 80);
            $t->string('environment', 12)->default('sandbox');   // sandbox | production
            $t->string('status', 14)->default('registered');     // registered | configured | tested | enabled | disabled | uninstalled
            $t->json('settings')->nullable();               // non-secret settings only
            $t->unsignedInteger('timeout_seconds')->default(15);
            $t->unsignedTinyInteger('max_retries')->default(3);
            $t->string('config_hash', 64)->nullable();      // hash of settings + secret versions + environment
            $t->string('tested_hash', 64)->nullable();      // config_hash at the last successful test
            $t->timestamp('last_test_at')->nullable();
            $t->boolean('last_test_ok')->nullable();
            $t->string('last_test_message', 255)->nullable();
            $t->timestamp('enabled_at')->nullable();
            $t->foreignId('enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('integration_secrets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('name', 40);
            $t->unsignedInteger('version');
            $t->text('ciphertext')->nullable();            // null once purged on uninstall
            $t->string('hint', 8)->nullable();              // last 4 characters, never more
            $t->boolean('active')->default(true);
            $t->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('retired_at')->nullable();
            $t->timestamps();
            $t->unique(['integration_id', 'name', 'version']);
        });
        Schema::create('integration_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('correlation_id', 40)->index();
            $t->string('action', 40);
            $t->string('status', 12);                       // pending | ok | failed | unknown | reconciled
            $t->string('environment', 12);
            $t->string('external_ref', 100)->nullable()->index();
            $t->string('idempotency_key', 80)->nullable()->unique();
            $t->boolean('retryable')->default(false);       // transport failure that is safe to repeat
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->unsignedInteger('secret_version')->nullable();   // which credential version the call used
            $t->string('error_code', 40)->nullable();
            $t->string('message', 255)->nullable();
            $t->json('detail')->nullable();                 // redacted
            $t->text('payload_enc')->nullable();            // the request, encrypted, so a safe retry can repeat it exactly
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['integration_id', 'status']);
        });
        Schema::create('backup_records', function (Blueprint $t) {
            $t->id();
            $t->string('status', 10);                       // ok | failed
            $t->string('path', 255)->nullable();
            $t->unsignedBigInteger('bytes')->default(0);
            $t->string('checksum', 64)->nullable();
            $t->json('manifest')->nullable();               // table => rows
            $t->boolean('offsite_ok')->nullable();
            $t->string('message', 255)->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->boolean('verified_ok')->nullable();
            $t->string('verified_how', 12)->nullable();     // integrity | restore
            $t->string('verified_message', 255)->nullable();
            $t->timestamp('pruned_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['backup_records', 'integration_events', 'integration_secrets', 'integrations'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
