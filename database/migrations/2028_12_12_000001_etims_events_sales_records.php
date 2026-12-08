<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** eTIMS events for sales documents, the Sales Record (other sales, payments received, payment receipts), and the supplier's own eTIMS number on supplier invoices. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('etims_events', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 12);                                   // sale | payment | credit_note
            $t->string('doc_type', 30);                               // ar_invoice | sales_record | event_invoice | ar_credit_note
            $t->unsignedBigInteger('doc_id');
            $t->string('ref', 40)->default('');                       // distinguishes several payments on one document
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $t->bigInteger('amount_cents')->default(0);
            $t->string('status', 10)->default('pending');             // pending | accepted | rejected | error | recorded (payments are logged, not sent)
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->unsignedBigInteger('invc_no')->nullable()->unique();  // the number KRA sees; one running sequence per business
            $t->json('request')->nullable();
            $t->json('response')->nullable();
            $t->string('error', 255)->nullable();
            $t->string('cu_invoice_no', 60)->nullable();
            $t->string('receipt_ref', 60)->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['kind', 'doc_type', 'doc_id', 'ref']);
            $t->index('status');
        });
        Schema::create('sales_records', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();                       // SR-AAA-000001
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $t->string('customer_name', 120);
            $t->string('customer_pin', 20)->nullable();
            $t->date('record_date');
            $t->date('due_date')->nullable();
            $t->string('mode', 6)->default('cash');                   // cash: reported to eTIMS when fully paid (part payments are deposits) | credit: reported when posted
            $t->string('status', 8)->default('draft');                // draft | posted | void
            $t->json('lines');
            $t->bigInteger('subtotal_cents')->default(0);
            $t->bigInteger('tax_cents')->default(0);
            $t->bigInteger('total_cents')->default(0);
            $t->bigInteger('paid_cents')->default(0);
            $t->string('notes', 500)->nullable();
            $t->string('void_reason', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('posted_at')->nullable();
            $t->timestamps();
            $t->index(['site_id', 'status']);
        });
        Schema::create('sales_receipts', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();                       // RCP-AAA-000001
            $t->foreignId('sales_record_id')->constrained()->cascadeOnDelete();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->bigInteger('amount_cents');
            $t->string('method', 12);
            $t->foreignId('financial_account_id')->constrained('financial_accounts');
            $t->unsignedBigInteger('account_entry_id')->nullable();
            $t->string('reference', 80)->nullable();
            $t->date('received_on');
            $t->string('kind', 8);                                    // deposit (the record is not fully paid yet) | payment
            $t->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::table('supplier_invoices', function (Blueprint $t) {
            $t->string('supplier_cu_no', 60)->nullable();             // the eTIMS (control unit) invoice number printed on the supplier's own invoice
        });
    }

    public function down(): void
    {
        Schema::table('supplier_invoices', fn (Blueprint $t) => $t->dropColumn('supplier_cu_no'));
        foreach (['sales_receipts', 'sales_records', 'etims_events'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
