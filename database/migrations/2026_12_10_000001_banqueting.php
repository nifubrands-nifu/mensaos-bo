<?php

use App\Support\ChartDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venues', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('kind', 12)->default('room');                               // room, hall, outdoor, dining
            $t->unsignedSmallInteger('seated_capacity');
            $t->unsignedSmallInteger('standing_capacity')->nullable();
            $t->boolean('is_active')->default(true);
            $t->string('notes', 255)->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'name']);
        });
        Schema::create('bq_packages', function (Blueprint $t) {                    // a menu or service to add to a quotation at its current price
            $t->id();
            $t->string('name', 100)->unique();
            $t->string('kind', 10)->default('menu');                               // menu, venue, service, other
            $t->string('description', 255)->nullable();
            $t->unsignedBigInteger('unit_price_cents');
            $t->boolean('per_guest')->default(true);
            $t->unsignedSmallInteger('tax_bp')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('reservations', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();                                    // RSV-AAA-000001
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('venue_id')->nullable()->constrained('venues')->nullOnDelete();
            $t->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $t->string('guest_name', 100);
            $t->string('phone', 40)->nullable();
            $t->unsignedSmallInteger('party_size');
            $t->timestamp('starts_at');                                            // UTC; entered and shown in the site's timezone
            $t->unsignedSmallInteger('duration_min')->default(90);
            $t->string('status', 12)->default('confirmed');                        // requested, confirmed, seated, completed, cancelled, no_show
            $t->string('table_label', 30)->nullable();
            $t->string('notes', 255)->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->string('request_key', 64)->nullable()->unique();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('seated_at')->nullable();
            $t->timestamps();
            $t->index(['site_id', 'starts_at']);
        });
        Schema::create('events', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();                                    // EVT-AAA-000001
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('venue_id')->constrained('venues');
            $t->foreignId('customer_id')->constrained('customers');
            $t->foreignId('corporate_account_id')->nullable()->constrained('corporate_accounts')->nullOnDelete();
            $t->string('name', 120);
            $t->string('kind', 12)->default('other');                              // wedding, corporate, birthday, conference, other
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->unsignedSmallInteger('guests_expected');
            $t->unsignedSmallInteger('guests_guaranteed')->nullable();             // the number billed at least
            $t->unsignedSmallInteger('guests_final')->nullable();                  // counted on the day
            $t->string('status', 12)->default('enquiry');                          // enquiry, quoted, confirmed, completed, invoiced, cancelled
            $t->unsignedInteger('deposit_required_cents')->default(0);
            $t->string('deposit_waived_reason', 255)->nullable();
            $t->string('dietary_notes', 500)->nullable();
            $t->string('notes', 500)->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->string('request_key', 64)->nullable()->unique();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
            $t->index(['venue_id', 'starts_at']);
            $t->index(['site_id', 'starts_at']);
        });
        Schema::create('event_lines', function (Blueprint $t) {                    // the working quotation: free to change until the event is confirmed
            $t->id();
            $t->foreignId('event_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->string('kind', 10)->default('menu');
            $t->string('description', 200);
            $t->decimal('qty', 10, 2)->default(1);                                 // ignored for per-guest lines
            $t->boolean('per_guest')->default(false);
            $t->unsignedBigInteger('unit_price_cents');
            $t->unsignedSmallInteger('tax_bp')->default(0);
            $t->timestamps();
        });
        Schema::create('event_quotes', function (Blueprint $t) {                   // what was offered, kept exactly as issued
            $t->id();
            $t->foreignId('event_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('version');
            $t->string('status', 10)->default('issued');                           // issued, superseded, accepted, expired
            $t->unsignedSmallInteger('guests');
            $t->json('lines');
            $t->unsignedBigInteger('subtotal_cents');
            $t->unsignedBigInteger('tax_cents');
            $t->unsignedBigInteger('total_cents');
            $t->date('valid_until');
            $t->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('accepted_at')->nullable();
            $t->timestamps();
            $t->unique(['event_id', 'version']);
        });
        Schema::create('event_ledger', function (Blueprint $t) {                   // money held for an event; append-only, the balance is the sum
            $t->id();
            $t->foreignId('event_id')->constrained()->cascadeOnDelete();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('type', 10);                                                // deposit, payment, refund, forfeit, applied, reversal
            $t->bigInteger('amount_cents');
            $t->string('reference', 80)->nullable();
            $t->string('reason', 255)->nullable();
            $t->foreignId('account_entry_id')->nullable()->constrained('account_entries')->nullOnDelete();
            $t->string('source_key', 64)->nullable()->unique();
            $t->unsignedBigInteger('reverses_id')->nullable()->unique();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index('event_id');
        });
        Schema::create('event_invoices', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();                                    // EIN-AAA-000001
            $t->foreignId('event_id')->unique()->constrained()->cascadeOnDelete(); // one invoice per event
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->constrained('customers');
            $t->date('invoice_date');
            $t->unsignedSmallInteger('guests_billed');
            $t->json('lines');
            $t->unsignedBigInteger('subtotal_cents');
            $t->unsignedBigInteger('tax_cents');
            $t->unsignedBigInteger('total_cents');
            $t->unsignedBigInteger('deposits_applied_cents')->default(0);
            $t->unsignedBigInteger('charged_to_account_cents')->default(0);
            $t->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::table('sales', function (Blueprint $t) {
            $t->foreignId('event_id')->nullable()->constrained('events')->nullOnDelete();           // an order rung for an event, when the POS said
        });

        $cf = DB::table('cf_items')->pluck('id', 'code');
        $now = now();
        foreach (['event_deposits', 'event_revenue'] as $key) {
            [$code, $name, $type, $class, $cfCode] = ChartDefaults::ACCOUNTS[$key];
            if (! DB::table('gl_accounts')->where('system_key', $key)->exists() && ! DB::table('gl_accounts')->where('code', $code)->exists()) {
                DB::table('gl_accounts')->insert(['code' => $code, 'name' => $name, 'type' => $type, 'class' => $class, 'system_key' => $key, 'cf_item_id' => $cfCode ? ($cf[$cfCode] ?? null) : null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $t) => $t->dropConstrainedForeignId('event_id'));
        foreach (['event_invoices', 'event_ledger', 'event_quotes', 'event_lines', 'events', 'reservations', 'bq_packages', 'venues'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
