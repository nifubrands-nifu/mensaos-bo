<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $t) {
            $t->json('notify')->nullable();                                    // channels the guest chose: email, sms, whatsapp
            $t->unsignedInteger('deposit_cents')->default(0);                  // what was asked at booking time (rules can change later; this does not)
            $t->string('deposit_status', 12)->default('none');                 // none, due, paid, refund_due, refunded, forfeited, waived
            $t->timestamp('deposit_due_at')->nullable();                       // pay by: an unpaid hold is released after this
            $t->json('deposit_terms')->nullable();                             // snapshot: rule name, refund policy and the time refunds close
        });
        Schema::table('venues', function (Blueprint $t) {
            $t->boolean('online_bookable')->default(false);                    // offered as an "area" on the public booking page
        });

        Schema::create('deposit_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('priority')->default(10);                 // the highest matching rule wins; amount 0 = "no deposit" for that case
            $t->json('weekdays')->nullable();                                  // 0 (Sun) to 6 (Sat); empty = every day
            $t->date('date_from')->nullable();
            $t->date('date_to')->nullable();
            $t->string('time_from', 5)->nullable();
            $t->string('time_to', 5)->nullable();
            $t->foreignId('venue_id')->nullable()->constrained('venues')->nullOnDelete();   // the area; empty = every area
            $t->unsignedSmallInteger('min_party')->default(1);
            $t->unsignedSmallInteger('max_party')->nullable();
            $t->string('mode', 10)->default('per_guest');                      // per_guest or flat
            $t->unsignedInteger('amount_cents')->default(0);
            $t->unsignedInteger('max_cents')->nullable();
            $t->unsignedSmallInteger('hold_hours')->default(24);               // time the guest has to pay before the table is released
            $t->string('refund_policy', 8)->default('until');                  // always, until, never
            $t->unsignedSmallInteger('refund_hours')->default(24);             // for "until": hours before the booking when refunds close
            $t->timestamps();
            $t->index(['site_id', 'is_active']);
        });

        // Append-only: the balance is the sum. A mistake is corrected by a reversing line, never an edit.
        Schema::create('reservation_deposit_ledger', function (Blueprint $t) {
            $t->id();
            $t->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('type', 10);                                            // received, refund, forfeit, waive
            $t->unsignedInteger('amount_cents');
            $t->string('method', 20)->nullable();
            $t->string('reference', 100)->nullable();
            $t->string('reason', 255)->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('request_key', 64)->nullable()->unique();
            $t->timestamp('created_at')->useCurrent();
            $t->index('reservation_id');
        });

        Schema::create('guest_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $t->string('channel', 10);                                         // email, sms, whatsapp
            $t->string('kind', 20);                                            // confirmation, requested, cancelled, deposit_due, deposit_received, reminder, manual
            $t->string('to', 160);
            $t->string('subject', 160)->nullable();
            $t->text('body');
            $t->string('status', 10)->default('queued');                       // queued, sent, failed, unknown, skipped
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->string('provider_ref', 100)->nullable();
            $t->string('last_error', 255)->nullable();
            $t->string('dedupe_key', 80)->nullable()->unique();                // the same message is never queued twice
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_messages');
        Schema::dropIfExists('reservation_deposit_ledger');
        Schema::dropIfExists('deposit_rules');
        Schema::table('venues', fn (Blueprint $t) => $t->dropColumn('online_bookable'));
        Schema::table('reservations', fn (Blueprint $t) => $t->dropColumn(['notify', 'deposit_cents', 'deposit_status', 'deposit_due_at', 'deposit_terms']));
    }
};
