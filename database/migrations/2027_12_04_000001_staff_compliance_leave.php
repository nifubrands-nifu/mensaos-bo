<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What has to be tracked for staff (a health certificate, a medical test) and for how long each one stays valid.
        Schema::create('compliance_kinds', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name', 80);
            $t->string('doc_type', 20)->default('health_cert');   // health_cert | test | certificate | medical
            $t->unsignedSmallInteger('validity_days')->nullable(); // used to suggest the expiry from the issue date
            $t->unsignedSmallInteger('warn_days')->nullable();     // null = the Back Office default
            $t->boolean('is_required')->default(false);            // a person without a current one shows as "missing"
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::table('employee_documents', function (Blueprint $t) {
            $t->foreignId('kind_id')->nullable()->after('type')->constrained('compliance_kinds')->nullOnDelete();
            $t->string('result', 12)->nullable();                  // pass | fail | pending (for tests)
            $t->string('issuer', 120)->nullable();                 // clinic, laboratory or authority
        });
        // One notice per document, threshold, channel and recipient, so a daily run never repeats itself.
        Schema::create('compliance_notices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained('employee_documents')->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 10);                                // d30 | d14 | d7 | expired
            $t->string('channel', 10);                             // app | email
            $t->string('recipient', 160);
            $t->string('status', 10)->default('sent');
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->unique(['document_id', 'kind', 'channel', 'recipient'], 'compliance_notice_once');
        });

        Schema::table('leave_requests', function (Blueprint $t) {
            $t->foreignId('cover_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $t->foreignId('recommended_by')->nullable();
            $t->timestamp('recommended_at')->nullable();
            $t->string('attachment_path')->nullable();
            $t->string('attachment_name', 190)->nullable();
        });
        // Every step of a request, in order: who did what and when.
        Schema::create('leave_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('leave_request_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable();
            $t->string('kind', 20);                                // requested | recommended | approved | rejected | cancelled | comment
            $t->string('note', 255)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index('leave_request_id');
        });

        $now = now();
        foreach ([['health_cert', 'Health certificate', 'health_cert', 365, 1], ['food_handler', 'Food handler certificate', 'certificate', 365, 1], ['medical_test', 'Medical test', 'test', 180, 0]] as [$code, $name, $type, $days, $req]) {
            DB::table('compliance_kinds')->insert(['code' => $code, 'name' => $name, 'doc_type' => $type, 'validity_days' => $days, 'is_required' => (bool) $req, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_events');
        Schema::table('leave_requests', function (Blueprint $t) {
            $t->dropConstrainedForeignId('cover_employee_id');
            $t->dropColumn(['recommended_by', 'recommended_at', 'attachment_path', 'attachment_name']);
        });
        Schema::dropIfExists('compliance_notices');
        Schema::table('employee_documents', function (Blueprint $t) {
            $t->dropConstrainedForeignId('kind_id');
            $t->dropColumn(['result', 'issuer']);
        });
        Schema::dropIfExists('compliance_kinds');
    }
};
