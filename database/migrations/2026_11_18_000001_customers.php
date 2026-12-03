<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->nullable()->unique();                 // CUS-000001: the stable ID every other record points at
            $t->string('type', 10)->default('person');                      // person, company
            $t->string('display_name', 120);
            $t->string('legal_name', 160)->nullable();
            $t->string('language', 8)->nullable();
            $t->text('notes')->nullable();                                  // service notes; restricted
            $t->string('card_number', 40)->nullable()->unique();            // membership / swipe card, as the POS knows it
            $t->string('status', 10)->default('active');                    // active, inactive, merged, erased
            $t->foreignId('merged_into_id')->nullable()->constrained('customers')->nullOnDelete();
            $t->string('source', 20)->default('staff');                     // staff, pos, import, web, event
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('last_activity_at')->nullable();
            $t->timestamp('erased_at')->nullable();
            $t->timestamps();
            $t->index('status');
            $t->index('display_name');
        });
        Schema::create('customer_contacts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('origin_customer_id')->nullable()->constrained('customers')->nullOnDelete();   // set when a merge moved it here
            $t->string('kind', 10);                                         // phone, email, whatsapp
            $t->string('value', 150);
            $t->string('normalized', 150);                                  // digits with country code, or lowercase email
            $t->string('label', 40)->nullable();
            $t->string('person_name', 100)->nullable();                     // for a company: who answers
            $t->boolean('is_primary')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->index(['kind', 'normalized']);
        });
        Schema::create('customer_addresses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('origin_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $t->string('label', 40)->nullable();                            // Home, Office, Gate B
            $t->string('line1', 150);
            $t->string('line2', 150)->nullable();
            $t->string('area', 80)->nullable();
            $t->string('city', 80)->nullable();
            $t->string('country', 2)->nullable();
            $t->string('instructions', 255)->nullable();                    // delivery instructions, gate codes: restricted
            $t->boolean('is_default')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('consent_records', function (Blueprint $t) {         // append-only: the latest row per customer, channel and purpose is the current answer
            $t->id();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->string('channel', 10);                                      // sms, email, whatsapp, call, post
            $t->string('purpose', 12);                                      // marketing, service, loyalty
            $t->boolean('granted');
            $t->string('source', 12);                                       // customer, staff, pos, paper, web, import
            $t->string('evidence', 255)->nullable();                        // form number, message id, note
            $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['customer_id', 'channel', 'purpose']);
        });
        Schema::create('customer_merges', function (Blueprint $t) {
            $t->id();
            $t->foreignId('survivor_id')->constrained('customers');
            $t->foreignId('merged_id')->constrained('customers');
            $t->json('snapshot');                                           // what the merged record held, so nothing is lost
            $t->string('reason', 255);
            $t->foreignId('merged_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('merged_at')->useCurrent();
            $t->timestamp('undone_at')->nullable();
            $t->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::create('customer_duplicate_dismissals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('low_id')->constrained('customers')->cascadeOnDelete();
            $t->foreignId('high_id')->constrained('customers')->cascadeOnDelete();
            $t->foreignId('dismissed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['low_id', 'high_id']);
        });
        Schema::create('customer_requests', function (Blueprint $t) {       // data export, correction and erasure requests from the customer
            $t->id();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 12);                                         // export, correction, erasure
            $t->string('status', 10)->default('open');                      // open, done, refused
            $t->string('note', 500)->nullable();
            $t->string('outcome', 255)->nullable();
            $t->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['customer_requests', 'customer_duplicate_dismissals', 'customer_merges', 'consent_records', 'customer_addresses', 'customer_contacts', 'customers'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
