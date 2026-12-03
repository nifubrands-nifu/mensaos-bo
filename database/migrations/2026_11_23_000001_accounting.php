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
        Schema::create('cf_items', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name', 100);
            $t->string('section', 10);                                   // operating, investing, financing
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('gl_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name', 120);
            $t->string('type', 10);                                      // asset, liability, equity, revenue, expense
            $t->string('class', 12)->nullable();                         // cash (bank and cash accounts), clearing, inventory, payable, sales, cogs, staff, opex
            $t->string('system_key', 30)->nullable()->unique();          // the posting rules find these accounts by key
            $t->foreignId('cf_item_id')->nullable()->constrained('cf_items')->nullOnDelete();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('gl_periods', function (Blueprint $t) {         // a month with no row is open
            $t->id();
            $t->string('period', 7)->unique();                           // 2026-11
            $t->string('status', 8)->default('open');                    // open, closed
            $t->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('changed_at')->nullable();
            $t->string('reason', 255)->nullable();
            $t->timestamps();
        });

        Schema::create('journal_entries', function (Blueprint $t) {     // append-only: a mistake is reversed by another entry
            $t->id();
            $t->string('number', 20)->nullable()->unique();
            $t->date('entry_date')->index();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->string('description', 255);
            $t->string('source_type', 30)->nullable();                   // stock_ledger, account_entry, supplier_invoice, payroll_run, sales_day; blank = manual
            $t->unsignedBigInteger('source_id')->nullable();
            $t->string('source_event', 40)->nullable();
            $t->string('status', 10)->default('posted');                 // posted, pending, rejected (pending and rejected only for manual journals)
            $t->unsignedBigInteger('reverses_id')->nullable()->unique();  // an entry can be reversed once
            $t->string('reason', 255)->nullable();
            $t->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['source_type', 'source_id', 'source_event']);    // posting the same event twice returns the first entry
            $t->index(['status', 'entry_date']);
        });

        Schema::create('journal_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $t->foreignId('gl_account_id')->constrained('gl_accounts');
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();   // blank = head office
            $t->unsignedBigInteger('debit_cents')->default(0);
            $t->unsignedBigInteger('credit_cents')->default(0);
            $t->string('memo', 160)->nullable();
            $t->index(['gl_account_id', 'site_id']);
        });

        Schema::table('financial_accounts', function (Blueprint $t) {
            $t->foreignId('gl_account_id')->nullable()->constrained('gl_accounts')->nullOnDelete();
        });
        Schema::table('expense_categories', function (Blueprint $t) {
            $t->foreignId('gl_account_id')->nullable()->constrained('gl_accounts')->nullOnDelete();
        });

        $now = now();
        foreach (ChartDefaults::CF as $code => [$name, $section]) {
            DB::table('cf_items')->insert(['code' => $code, 'name' => $name, 'section' => $section, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        $cf = DB::table('cf_items')->pluck('id', 'code');
        foreach (ChartDefaults::ACCOUNTS as $key => [$code, $name, $type, $class, $cfCode]) {
            DB::table('gl_accounts')->insert(['code' => $code, 'name' => $name, 'type' => $type, 'class' => $class, 'system_key' => $key, 'cf_item_id' => $cfCode ? $cf[$cfCode] : null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::table('expense_categories', fn (Blueprint $t) => $t->dropConstrainedForeignId('gl_account_id'));
        Schema::table('financial_accounts', fn (Blueprint $t) => $t->dropConstrainedForeignId('gl_account_id'));
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('gl_periods');
        Schema::dropIfExists('gl_accounts');
        Schema::dropIfExists('cf_items');
    }
};
