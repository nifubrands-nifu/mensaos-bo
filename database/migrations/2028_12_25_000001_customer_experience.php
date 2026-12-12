<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Customer Experience app: a waiting-list entry knows which member joined it, and members can choose the topics they want to hear about. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waitlist_entries', function (Blueprint $t) {
            $t->foreignId('customer_id')->nullable()->after('site_id')->constrained('customers')->nullOnDelete();
        });
        Schema::create('customer_interests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $t->string('topic', 40);
            $t->timestamps();
            $t->unique(['customer_id', 'topic']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_interests');
        Schema::table('waitlist_entries', function (Blueprint $t) {
            $t->dropConstrainedForeignId('customer_id');
        });
    }
};
