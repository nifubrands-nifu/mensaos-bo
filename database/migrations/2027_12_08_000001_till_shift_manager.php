<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $t) {
            $t->string('count_result', 8)->nullable();               // exact | short | over, from the POS when the till closed
            $t->unsignedTinyInteger('count_attempts')->default(0);
            $t->json('counts')->nullable();                          // every entry of the closing count: [{attempt, amount_cents, at}]
            $t->bigInteger('shortage_cents')->default(0);
            $t->bigInteger('surplus_cents')->default(0);
            $t->string('review_status', 10)->default('pending');     // pending | verified
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 250)->nullable();
            $t->index(['site_id', 'status', 'review_status']);
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $t) {
            $t->dropIndex(['site_id', 'status', 'review_status']);
            $t->dropConstrainedForeignId('reviewed_by');
            $t->dropColumn(['count_result', 'count_attempts', 'counts', 'shortage_cents', 'surplus_cents', 'review_status', 'reviewed_at', 'review_note']);
        });
    }
};
