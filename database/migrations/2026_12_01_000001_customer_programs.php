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
        Schema::create('corporate_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->nullable()->unique();                        // ACC-000001
            $t->foreignId('customer_id')->unique()->constrained('customers');      // the company; one account each
            $t->string('status', 10)->default('active');                           // active, on_hold, closed
            $t->unsignedBigInteger('credit_limit_cents')->default(0);
            $t->unsignedBigInteger('offline_limit_cents')->default(0);             // the most one sale may charge when the POS cannot reach us
            $t->unsignedSmallInteger('terms_days')->default(30);
            $t->string('billing_ref', 60)->nullable();                             // the customer's PO or cost-centre reference
            $t->string('billing_email', 150)->nullable();
            $t->boolean('over_limit')->default(false);                             // set when charges that arrived later pushed the balance past the limit
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('account_people', function (Blueprint $t) {                 // who may charge to the account
            $t->id();
            $t->foreignId('corporate_account_id')->constrained()->cascadeOnDelete();
            $t->string('name', 100);
            $t->string('card_number', 40)->nullable()->unique();
            $t->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $t->unsignedBigInteger('per_txn_limit_cents')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('customer_ledger', function (Blueprint $t) {               // append-only: the balance is the sum
            $t->id();
            $t->foreignId('corporate_account_id')->constrained();
            $t->string('type', 12);                                                // charge, refund, payment, credit, adjustment, reversal
            $t->bigInteger('amount_cents');                                        // signed: what they owe goes up with a charge
            $t->date('business_date');
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('ref_type', 20)->nullable();
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->string('source_key', 60)->nullable()->unique();                    // a sale's payment charges once; later changes post as a difference
            $t->string('reference', 80)->nullable();
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('reverses_id')->nullable()->unique();
            $t->unsignedBigInteger('account_entry_id')->nullable();                // the bank entry behind a payment
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['corporate_account_id', 'business_date']);
        });
        Schema::create('account_authorizations', function (Blueprint $t) {         // a hold made when the POS asks before charging
            $t->id();
            $t->foreignId('corporate_account_id')->constrained();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('order_ref', 40);
            $t->unsignedBigInteger('amount_cents');
            $t->string('idempotency_key', 64)->unique();
            $t->string('status', 10)->default('open');                             // open, used, expired
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['corporate_account_id', 'status']);
        });

        Schema::create('loyalty_rules', function (Blueprint $t) {                  // versioned: the rule in force on a sale's business date applies
            $t->id();
            $t->date('effective_from')->unique();
            $t->unsignedBigInteger('earn_unit_cents');                             // spend that earns points_per_unit
            $t->unsignedInteger('points_per_unit')->default(1);
            $t->unsignedInteger('redeem_value_cents');                             // what one point is worth
            $t->unsignedSmallInteger('expiry_months')->nullable();
            $t->unsignedInteger('min_redeem_points')->default(0);
            $t->json('tiers')->nullable();                                         // [{name, from_points, multiplier_pct}] by points earned in the last 12 months
            $t->json('exclude_methods')->nullable();                               // tender methods that earn nothing (voucher, gift card…)
            $t->string('reason', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('loyalty_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->unique()->constrained('customers');
            $t->string('status', 10)->default('active');                           // active, suspended, closed
            $t->date('enrolled_on');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('loyalty_ledger', function (Blueprint $t) {                 // append-only: the balance is the sum
            $t->id();
            $t->foreignId('loyalty_account_id')->constrained();
            $t->string('type', 10);                                                // earn, bonus, adjust, redeem, expire, reversal
            $t->integer('points');                                                 // signed
            $t->foreignId('sale_id')->nullable()->constrained('sales')->nullOnDelete();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('source_key', 64)->nullable()->unique();                    // a sale earns once; later changes post as a difference; a redeem key makes a retry safe
            $t->date('expires_on')->nullable();
            $t->string('reference', 80)->nullable();
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('reverses_id')->nullable()->unique();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index('loyalty_account_id');
        });

        Schema::create('vouchers', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('kind', 8);                                                 // amount, percent
            $t->unsignedBigInteger('value_cents')->nullable();
            $t->unsignedSmallInteger('percent_bp')->nullable();                    // basis points: 1000 = 10%
            $t->unsignedBigInteger('min_spend_cents')->default(0);
            $t->date('valid_from')->nullable();
            $t->date('valid_to')->nullable();
            $t->unsignedInteger('max_uses')->default(1);
            $t->unsignedInteger('uses')->default(0);
            $t->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();   // restricted to one customer
            $t->string('campaign', 80)->nullable();
            $t->string('status', 8)->default('issued');                            // issued, void
            $t->string('void_reason', 255)->nullable();
            $t->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index('campaign');
        });
        Schema::create('voucher_redemptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('voucher_id')->constrained();
            $t->string('idempotency_key', 64)->unique();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('order_ref', 40)->nullable();
            $t->unsignedBigInteger('order_total_cents');
            $t->unsignedBigInteger('amount_cents');                                // what it took off the bill
            $t->string('status', 10)->default('applied');                          // applied, reversed
            $t->string('reversed_reason', 255)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->timestamp('reversed_at')->nullable();
        });

        Schema::create('gift_cards', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->unique();
            $t->string('pin_hash', 100)->nullable();
            $t->string('status', 10)->default('inactive');                         // inactive, active, void, expired
            $t->string('currency', 3);
            $t->date('expires_on')->nullable();
            $t->foreignId('sold_site_id')->nullable()->constrained('sites')->nullOnDelete();
            $t->foreignId('purchaser_id')->nullable()->constrained('customers')->nullOnDelete();
            $t->timestamp('activated_at')->nullable();
            $t->string('void_reason', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('gift_card_ledger', function (Blueprint $t) {               // append-only: the balance is the sum
            $t->id();
            $t->foreignId('gift_card_id')->constrained();
            $t->string('type', 10);                                                // load, redeem, refund, adjust, expire, reversal
            $t->bigInteger('amount_cents');                                        // signed
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('order_ref', 40)->nullable();
            $t->string('idempotency_key', 64)->nullable()->unique();
            $t->string('tender', 30)->nullable();                                  // how a load was paid for
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('reverses_id')->nullable()->unique();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index('gift_card_id');
        });

        Schema::table('sales', function (Blueprint $t) {
            $t->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();   // who the order was for, when the POS said
        });

        // accounts the ledger needs for these programs, on installs that already have a chart
        $cf = DB::table('cf_items')->pluck('id', 'code');
        $now = now();
        foreach (['customer_receivable', 'gift_card_liability', 'breakage'] as $key) {
            [$code, $name, $type, $class, $cfCode] = ChartDefaults::ACCOUNTS[$key];
            if (! DB::table('gl_accounts')->where('system_key', $key)->exists() && ! DB::table('gl_accounts')->where('code', $code)->exists()) {
                DB::table('gl_accounts')->insert(['code' => $code, 'name' => $name, 'type' => $type, 'class' => $class, 'system_key' => $key, 'cf_item_id' => $cfCode ? ($cf[$cfCode] ?? null) : null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $t) => $t->dropConstrainedForeignId('customer_id'));
        foreach (['gift_card_ledger', 'gift_cards', 'voucher_redemptions', 'vouchers', 'loyalty_ledger', 'loyalty_accounts', 'loyalty_rules', 'account_authorizations', 'customer_ledger', 'account_people', 'corporate_accounts'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
