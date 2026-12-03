<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('expense_id')->constrained()->cascadeOnDelete();
            $t->string('original_name', 200);
            $t->string('path', 255);
            $t->string('mime', 100)->nullable();
            $t->unsignedBigInteger('size_bytes');
            $t->string('sha256', 64)->index();                          // the same picture attached to two claims is a duplicate
            $t->string('ocr_status', 12)->default('none');              // none | suggested | unreadable | unavailable
            $t->json('ocr_json')->nullable();                           // what the reader found: vendor, date, total, tax, receipt number
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::table('expense_categories', function (Blueprint $t) {
            $t->unsignedBigInteger('max_cents')->nullable()->after('name');                 // a claim above this is flagged
            $t->unsignedBigInteger('receipt_over_cents')->nullable()->after('max_cents');   // a receipt file is needed above this
        });
        Schema::table('expenses', function (Blueprint $t) {
            $t->json('policy_flags')->nullable()->after('status_reason');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', fn (Blueprint $t) => $t->dropColumn('policy_flags'));
        Schema::table('expense_categories', fn (Blueprint $t) => $t->dropColumn(['max_cents', 'receipt_over_cents']));
        Schema::dropIfExists('expense_receipts');
    }
};
