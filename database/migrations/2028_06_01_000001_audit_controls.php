<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('authorization_limits', function (Blueprint $t) {
            $t->id();
            $t->string('action', 24);                                      // journal.post | journal.approve | invoice.approve | payment.approve | credit.approve
            $t->string('subject_type', 6);                                 // role | user
            $t->string('subject_key', 40);                                 // the role name or the user id
            $t->unsignedBigInteger('max_cents');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['action', 'subject_type', 'subject_key']);
        });
        Schema::create('sod_waivers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('pair_key', 40);
            $t->string('reason', 255);
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->date('expires_on')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'pair_key']);
        });
        Schema::create('control_alerts', function (Blueprint $t) {
            $t->id();
            $t->string('fingerprint', 120)->unique();                      // the same finding is raised once
            $t->string('rule', 30);
            $t->string('severity', 8);                                     // low | medium | high
            $t->string('subject_type', 30)->nullable();
            $t->string('subject_key', 40)->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();   // the person whose activity it is
            $t->string('summary', 255);
            $t->string('status', 10)->default('open');                     // open | reviewed | dismissed
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 255)->nullable();
            $t->timestamp('detected_at')->useCurrent();
            $t->index(['status', 'severity']);
        });
        Schema::create('audit_evidence', function (Blueprint $t) {
            $t->id();
            $t->string('subject_type', 30);                                // journal_entry | close_period | supplier_invoice | ar_invoice | control_alert | other
            $t->string('subject_key', 40)->nullable();
            $t->string('title', 150);
            $t->string('original_name', 200);
            $t->string('path', 255);
            $t->string('mime', 100)->nullable();
            $t->unsignedBigInteger('size_bytes');
            $t->string('sha256', 64);
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['subject_type', 'subject_key']);
        });
    }

    public function down(): void
    {
        foreach (['audit_evidence', 'control_alerts', 'sod_waivers', 'authorization_limits'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
