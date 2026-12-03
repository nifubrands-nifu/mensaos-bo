<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('credit_limit_requests')) {   // safe to re-run after a half-finished migration
            Schema::create('credit_limit_requests', function (Blueprint $t) {   // a customer's credit limit goes up only when someone else approves it
            $t->id();
            $t->foreignId('corporate_account_id')->constrained('corporate_accounts')->cascadeOnDelete();
            $t->unsignedBigInteger('current_cents');
            $t->unsignedBigInteger('requested_cents');
            $t->unsignedBigInteger('requested_offline_cents')->nullable();
            $t->date('valid_until')->nullable();                             // a temporary increase falls back to the old limit after this date
            $t->unsignedBigInteger('reverts_to_cents')->nullable();
            $t->string('reason', 255);
            $t->string('status', 10)->default('pending');                    // pending, approved, rejected, withdrawn
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 255)->nullable();
            $t->timestamp('reverted_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
        }

        if (! Schema::hasTable('ledger_stock_reconciliations')) {
            Schema::create('ledger_stock_reconciliations', function (Blueprint $t) {   // a signed comparison of the stock records with the inventory accounts
            $t->id();
            $t->date('as_at');
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();   // blank = every site
            $t->bigInteger('ledger_cents');
            $t->bigInteger('stock_cents');
            $t->bigInteger('difference_cents');
            $t->string('explanation', 500)->nullable();
            $t->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['as_at', 'site_id']);
        });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_stock_reconciliations');
        Schema::dropIfExists('credit_limit_requests');
    }
};
