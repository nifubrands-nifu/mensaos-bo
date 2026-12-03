<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 8: go-live sign-offs and the defect register that gates them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('golive_signoffs', function (Blueprint $t) {
            $t->id();
            $t->string('item_key', 40)->unique();
            $t->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('note', 255);
            $t->timestamp('signed_at')->useCurrent();
        });
        Schema::create('golive_defects', function (Blueprint $t) {
            $t->id();
            $t->string('title', 160);
            $t->string('severity', 2);                       // P0 blocks go-live, P1 must be accepted by name, P2/P3 informational
            $t->string('status', 10)->default('open');       // open | resolved | accepted
            $t->text('detail')->nullable();
            $t->string('resolution', 255)->nullable();
            $t->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'severity']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('golive_defects');
        Schema::dropIfExists('golive_signoffs');
    }
};
