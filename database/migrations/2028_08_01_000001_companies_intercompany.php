<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $t) {          // a legal entity that owns sites; its books are the ledger lines of those sites
            $t->id();
            $t->string('code', 12)->unique();
            $t->string('name', 120);
            $t->string('currency', 3);
            $t->boolean('is_home')->default(false);                      // the company that also owns head-office lines (no site) and sites with no company
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::table('sites', function (Blueprint $t) {
            $t->foreignId('company_id')->nullable()->after('currency')->constrained('companies')->nullOnDelete();
        });
        Schema::create('ic_transactions', function (Blueprint $t) {    // one charge or loan between two companies, posted in each company's own currency
            $t->id();
            $t->string('number', 20)->unique();
            $t->foreignId('from_company_id')->constrained('companies');   // the lender / the company charging
            $t->foreignId('to_company_id')->constrained('companies');     // the borrower / the company charged
            $t->string('kind', 8);                                        // charge, loan
            $t->date('tx_date')->index();
            $t->unsignedBigInteger('from_cents');
            $t->unsignedBigInteger('to_cents');
            $t->string('from_currency', 3);
            $t->string('to_currency', 3);
            $t->string('description', 255);
            $t->string('status', 8)->default('open');                     // open, settled
            $t->date('settled_on')->nullable();
            $t->unsignedBigInteger('from_entry_id')->nullable();
            $t->unsignedBigInteger('to_entry_id')->nullable();
            $t->unsignedBigInteger('settle_from_entry_id')->nullable();
            $t->unsignedBigInteger('settle_to_entry_id')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ic_transactions');
        Schema::table('sites', fn (Blueprint $t) => $t->dropConstrainedForeignId('company_id'));
        Schema::dropIfExists('companies');
    }
};
