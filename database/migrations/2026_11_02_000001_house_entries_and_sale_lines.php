<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What was charged to and repaid on house accounts. account_code is the Back Office account's code; null = an account made on the POS.
        Schema::create('house_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('pos_entry_id');
            $t->string('type', 12);                       // charge | repayment
            $t->string('account_code', 80)->nullable()->index();
            $t->string('account_name', 100)->nullable();
            $t->string('kind', 14)->nullable();
            $t->string('employee', 100)->nullable();
            $t->bigInteger('amount_cents');
            $t->unsignedBigInteger('pos_order_id')->nullable();
            $t->string('method', 12)->nullable();
            $t->string('note', 250)->nullable();
            $t->unsignedBigInteger('pos_shift_id')->nullable();
            $t->timestamp('occurred_at')->nullable()->index();
            $t->unique(['site_id', 'pos_entry_id']);
        });

        // One row per sold line, so item and category reports are plain SQL.
        Schema::create('sale_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('name', 160);
            $t->string('sku', 60)->nullable()->index();
            $t->string('category', 80)->nullable()->index();
            $t->string('size', 40)->nullable();
            $t->decimal('qty', 10, 3)->default(1);
            $t->bigInteger('unit_cents')->default(0);
            $t->bigInteger('total_cents')->default(0);
        });

        // Sales that arrived before this phase already hold their lines as JSON.
        DB::table('sales')->whereNotNull('lines')->orderBy('id')->chunkById(200, function ($rows) {
            foreach ($rows as $s) {
                $lines = json_decode((string) $s->lines, true);
                foreach (is_array($lines) ? $lines : [] as $l) {
                    DB::table('sale_lines')->insert(['sale_id' => $s->id, 'site_id' => $s->site_id, 'name' => mb_substr((string) ($l['name'] ?? '?'), 0, 160), 'sku' => $l['sku'] ?? null,
                        'category' => $l['category'] ?? null, 'size' => $l['size'] ?? null, 'qty' => (float) ($l['qty'] ?? 1), 'unit_cents' => (int) ($l['unit_price_cents'] ?? 0), 'total_cents' => (int) ($l['total_cents'] ?? 0)]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_lines');
        Schema::dropIfExists('house_entries');
    }
};
