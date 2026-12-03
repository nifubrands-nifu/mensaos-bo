<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $t) {
            $t->string('code', 3)->primary();
            $t->string('name', 60);
            $t->string('symbol', 6);
            $t->unsignedTinyInteger('minor_units')->default(2);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('fx_rates', function (Blueprint $t) {
            $t->id();
            $t->string('base', 3);                                                   // 1 base = rate quote
            $t->string('quote', 3);
            $t->unsignedBigInteger('rate_e8');                                       // rate x 10^8, exact
            $t->string('kind', 10)->default('reference');                            // reference, buy, sell
            $t->string('source', 10)->default('manual');                             // manual, imported
            $t->timestamp('effective_at');                                           // UTC
            $t->timestamp('expires_at')->nullable();
            $t->string('status', 10)->default('pending');                            // pending, approved, rejected, withdrawn
            $t->string('note', 255)->nullable();
            $t->string('decision_note', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->index(['base', 'quote', 'kind', 'status', 'effective_at'], 'fx_lookup');
        });
        Schema::table('sales', function (Blueprint $t) {
            $t->string('fx_status', 8)->nullable();                                  // same, pos, bo, missing; null = never converted
            $t->string('fx_from', 3)->nullable();
            $t->string('fx_to', 3)->nullable();                                      // the reporting currency when the sale was converted
            $t->unsignedBigInteger('fx_rate_id')->nullable();
            $t->unsignedBigInteger('fx_rate_e8')->nullable();
            $t->boolean('fx_inverse')->default(false);                               // the stored rate is quoted the other way round
            $t->string('fx_rounding', 10)->nullable();
            $t->bigInteger('fx_total_cents')->nullable();
            $t->bigInteger('fx_tax_cents')->nullable();
            $t->timestamp('fx_at')->nullable();
            $t->string('fx_note', 160)->nullable();
            $t->index(['fx_status', 'fx_from']);
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            $t->dropIndex(['fx_status', 'fx_from']);
            $t->dropColumn(['fx_status', 'fx_from', 'fx_to', 'fx_rate_id', 'fx_rate_e8', 'fx_inverse', 'fx_rounding', 'fx_total_cents', 'fx_tax_cents', 'fx_at', 'fx_note']);
        });
        Schema::dropIfExists('fx_rates');
        Schema::dropIfExists('currencies');
    }
};
