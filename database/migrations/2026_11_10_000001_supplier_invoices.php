<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_invoices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supplier_id')->constrained();
            $t->foreignId('purchase_order_id')->constrained();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('invoice_no', 60);                              // the supplier's number; one per supplier, so an invoice cannot be entered twice
            $t->date('invoice_date');
            $t->date('due_date');
            $t->unsignedBigInteger('stated_total_cents');              // what the paper invoice says
            $t->unsignedBigInteger('lines_total_cents');               // what the lines add up to
            $t->string('status', 16)->default('entered');              // entered, approved, disputed, void
            $t->json('exceptions')->nullable();                        // mismatches found against the order and what was received
            $t->string('status_reason', 255)->nullable();
            $t->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->unique(['supplier_id', 'invoice_no']);
            $t->index(['site_id', 'status']);
        });
        Schema::create('supplier_invoice_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supplier_invoice_id')->constrained()->cascadeOnDelete();
            $t->foreignId('purchase_order_line_id')->constrained();
            $t->decimal('qty', 14, 3);
            $t->unsignedBigInteger('unit_cost_cents');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_lines');
        Schema::dropIfExists('supplier_invoices');
    }
};
