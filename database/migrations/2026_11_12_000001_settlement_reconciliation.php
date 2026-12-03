<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_payments', function (Blueprint $t) {
            $t->string('reference', 80)->nullable()->index();          // the provider/merchant reference the POS kept for the payment, when it sends one
        });
        Schema::create('settlement_imports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('provider', 60);
            $t->string('pos_tender', 60);                              // which POS payment type this provider settles (method or label, e.g. "card")
            $t->string('file_name', 120)->nullable();
            $t->unsignedInteger('rows_imported')->default(0);
            $t->unsignedInteger('rows_skipped')->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('provider_transactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('settlement_import_id')->constrained()->cascadeOnDelete();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('provider', 60);
            $t->string('provider_ref', 80);
            $t->string('kind', 12);                                    // sale, refund, chargeback
            $t->bigInteger('gross_cents');
            $t->bigInteger('fee_cents')->default(0);
            $t->bigInteger('net_cents');
            $t->string('currency', 3);
            $t->timestamp('authorized_at')->nullable();                // when the provider authorised it
            $t->date('settled_on')->nullable();                        // when the money reached the bank: a different moment from the sale
            $t->string('pos_reference', 80)->nullable();
            $t->string('status', 10)->default('exception');            // matched, exception, accepted
            $t->string('exception_reason', 255)->nullable();
            $t->unsignedBigInteger('sale_payment_id')->nullable()->index();
            $t->string('match_basis', 12)->nullable();                 // reference, amount_time, manual
            $t->bigInteger('variance_cents')->default(0);              // provider gross minus the POS payment amount
            $t->string('resolution_note', 255)->nullable();
            $t->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['provider', 'provider_ref', 'kind']);
            $t->index(['settlement_import_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_transactions');
        Schema::dropIfExists('settlement_imports');
        Schema::table('sale_payments', function (Blueprint $t) {
            $t->dropIndex(['reference']);
        });
        Schema::table('sale_payments', function (Blueprint $t) {
            $t->dropColumn('reference');
        });
    }
};
