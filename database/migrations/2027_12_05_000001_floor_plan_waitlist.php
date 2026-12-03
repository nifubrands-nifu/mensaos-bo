<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The tables of a venue, with where they sit on its floor plan (x and y are percentages of the plan).
        Schema::create('venue_tables', function (Blueprint $t) {
            $t->id();
            $t->foreignId('venue_id')->constrained('venues')->cascadeOnDelete();
            $t->string('label', 30);
            $t->unsignedSmallInteger('seats')->default(2);
            $t->string('shape', 8)->default('square');            // square | round
            $t->decimal('x', 5, 2)->default(50);
            $t->decimal('y', 5, 2)->default(50);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['venue_id', 'label']);
        });
        Schema::table('reservations', function (Blueprint $t) {
            $t->foreignId('table_id')->nullable()->after('venue_id')->constrained('venue_tables')->nullOnDelete();
        });
        // Guests waiting for a table, in the order they came.
        Schema::create('waitlist_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('venue_id')->nullable()->constrained('venues')->nullOnDelete();
            $t->string('guest_name', 100);
            $t->string('phone', 40)->nullable();
            $t->unsignedSmallInteger('party_size');
            $t->unsignedSmallInteger('quoted_minutes')->nullable();   // the wait the guest was told
            $t->string('notes', 255)->nullable();
            $t->string('status', 10)->default('waiting');             // waiting | notified | seated | left
            $t->timestamp('notified_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['site_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waitlist_entries');
        Schema::table('reservations', function (Blueprint $t) {
            $t->dropConstrainedForeignId('table_id');
        });
        Schema::dropIfExists('venue_tables');
    }
};
