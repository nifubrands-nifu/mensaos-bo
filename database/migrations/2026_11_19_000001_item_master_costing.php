<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storages', function (Blueprint $t) {                // where stock is kept and accounted: a site can have several (bar, kitchen, dry store)
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('code', 20);
            $t->string('name', 80);
            $t->string('kind', 12)->default('store');                       // store, kitchen, bar, other
            $t->boolean('is_default')->default(false);
            $t->boolean('is_active')->default(true);
            $t->string('description', 255)->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'code']);
        });
        Schema::create('storage_responsibles', function (Blueprint $t) {    // who answers for a shortage here
            $t->id();
            $t->foreignId('storage_id')->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->unique(['storage_id', 'employee_id']);
        });
        Schema::create('accounting_categories', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name', 80);
            $t->boolean('is_main')->default(false);                         // the default for new items
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('stock_groups', function (Blueprint $t) {            // multilevel classification of stock items
            $t->id();
            $t->foreignId('parent_id')->nullable()->constrained('stock_groups')->nullOnDelete();
            $t->string('code', 20)->unique();
            $t->string('name', 80);
            $t->unsignedInteger('position')->default(0);
            $t->decimal('markup_pct', 8, 2)->nullable();                    // default for new items in the group
            $t->boolean('fixed_price')->default(false);
            $t->foreignId('accounting_category_id')->nullable()->constrained('accounting_categories')->nullOnDelete();
            $t->string('tax_code', 40)->nullable();                         // code of a Tax in the configuration
            $t->decimal('min_qty', 14, 3)->nullable();                      // default levels for new items in the group
            $t->decimal('max_qty', 14, 3)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('allergen_groups', function (Blueprint $t) {
            $t->id();
            $t->string('code', 12)->unique();
            $t->string('name', 60);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('tag_groups', function (Blueprint $t) {              // Food, Drinks, Energy value…
            $t->id();
            $t->string('name', 60)->unique();
            $t->boolean('multiple')->default(false);                        // several tags of this group on one item
            $t->timestamps();
        });
        Schema::create('tags', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tag_group_id')->constrained()->cascadeOnDelete();
            $t->string('name', 60);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['tag_group_id', 'name']);
        });
        Schema::table('stock_items', function (Blueprint $t) {
            $t->string('item_type', 14)->default('product');                // product, semi_finished, service
            $t->foreignId('stock_group_id')->nullable()->constrained('stock_groups')->nullOnDelete();
            $t->foreignId('accounting_category_id')->nullable()->constrained('accounting_categories')->nullOnDelete();
            $t->string('tax_code', 40)->nullable();
            $t->string('quick_code', 20)->nullable()->unique();             // short code used at the till
            $t->string('full_name', 150)->nullable();
            $t->string('foreign_name', 150)->nullable();
            $t->string('description', 500)->nullable();
            $t->decimal('markup_pct', 8, 2)->nullable();
            $t->boolean('fixed_price')->default(false);                     // excluded from automatic sale price
            $t->unsignedInteger('shelf_life_hours')->nullable();
            $t->decimal('unit_weight_kg', 10, 4)->nullable();               // weight of one base unit, for items not measured in kg
            $t->boolean('sold_by_weight')->default(false);
            $t->unsignedBigInteger('estimated_cost_cents')->nullable();     // used until the first receipt, and when a unit has never been bought
            $t->decimal('cold_loss_pct', 6, 2)->default(0);
            $t->decimal('heat_loss_pct', 6, 2)->default(0);
            $t->json('allergen_ids')->nullable();
            $t->json('tag_ids')->nullable();
        });
        Schema::create('stock_levels', function (Blueprint $t) {            // min and max per storage; blank = no control
            $t->id();
            $t->foreignId('storage_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $t->decimal('min_qty', 14, 3)->nullable();
            $t->decimal('max_qty', 14, 3)->nullable();
            $t->unique(['storage_id', 'stock_item_id']);
        });
        Schema::create('packing_units', function (Blueprint $t) {           // a case of 24, a 330 ml bottle: how many base units it holds
            $t->id();
            $t->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $t->string('code', 20);
            $t->string('name', 60);
            $t->decimal('qty_base', 14, 4);
            $t->decimal('weight_kg', 10, 4)->nullable();
            $t->boolean('is_receiving')->default(false);                    // the unit goods normally arrive in
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['stock_item_id', 'code']);
        });
        Schema::create('item_barcodes', function (Blueprint $t) {
            $t->id();
            $t->string('barcode', 40)->unique();
            $t->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $t->foreignId('packing_unit_id')->nullable()->constrained('packing_units')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('supplier_products', function (Blueprint $t) {       // what the supplier calls it on their documents, and its supply price
            $t->id();
            $t->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $t->string('supplier_name', 150);
            $t->string('supplier_code', 60)->nullable();
            $t->unsignedBigInteger('price_cents')->nullable();              // per packing unit (or per base unit when none)
            $t->foreignId('packing_unit_id')->nullable()->constrained('packing_units')->nullOnDelete();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['supplier_id', 'stock_item_id', 'supplier_code'], 'sp_unique');
            $t->index(['supplier_id', 'supplier_code']);
        });
        Schema::create('stock_balances', function (Blueprint $t) {          // running quantity and moving weighted average cost per storage and item
            $t->id();
            $t->foreignId('storage_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $t->decimal('qty', 14, 3)->default(0);
            $t->decimal('avg_cost', 18, 4)->default(0);                     // cents per base unit
            $t->unsignedBigInteger('last_cost_cents')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['storage_id', 'stock_item_id']);
        });
        Schema::table('stock_ledger', function (Blueprint $t) {
            $t->foreignId('storage_id')->nullable()->after('site_id')->constrained('storages')->nullOnDelete();
            $t->index(['storage_id', 'stock_item_id']);
        });

        // Existing stock moves into a "Main" storage per site, and the running balances are rebuilt from the ledger in order.
        $now = now();
        foreach (DB::table('sites')->pluck('id') as $siteId) {
            DB::table('storages')->insert(['site_id' => $siteId, 'code' => 'MAIN', 'name' => 'Main storage', 'kind' => 'store', 'is_default' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        $default = DB::table('storages')->where('is_default', true)->pluck('id', 'site_id');
        $bal = [];
        foreach (DB::table('stock_ledger')->orderBy('id')->cursor() as $row) {
            $sid = $default[$row->site_id] ?? null;
            if (! $sid) {
                continue;
            }
            $k = $sid.'-'.$row->stock_item_id;
            $b = $bal[$k] ?? ['qty' => 0.0, 'avg' => 0.0, 'last' => null];
            $q = (float) $row->qty;
            if ($q > 0) {
                $cost = (float) ($row->unit_cost_cents ?? ($b['avg'] > 0 ? $b['avg'] : ($b['last'] ?? 0)));
                $b['avg'] = $b['qty'] <= 0 ? $cost : (($b['qty'] * $b['avg']) + ($q * $cost)) / ($b['qty'] + $q);
                $row->type === 'receipt' && $row->unit_cost_cents !== null && $b['last'] = (int) $row->unit_cost_cents;
            }
            $b['qty'] = round($b['qty'] + $q, 3);
            $bal[$k] = $b;
            DB::table('stock_ledger')->where('id', $row->id)->update(['storage_id' => $sid, 'unit_cost_cents' => $row->unit_cost_cents ?? ($q < 0 && $b['avg'] > 0 ? (int) round($b['avg']) : null)]);
        }
        foreach ($bal as $k => $b) {
            [$sid, $iid] = explode('-', $k);
            DB::table('stock_balances')->insert(['storage_id' => $sid, 'stock_item_id' => $iid, 'qty' => $b['qty'], 'avg_cost' => round($b['avg'], 4), 'last_cost_cents' => $b['last'], 'updated_at' => $now]);
        }
        DB::table('accounting_categories')->insert([
            ['code' => 'PRODUCT', 'name' => 'Product', 'is_main' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'PACKAGE', 'name' => 'Package', 'is_main' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'CONDIMENT', 'name' => 'Condiments', 'is_main' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'SERVICE', 'name' => 'Service', 'is_main' => false, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::table('stock_ledger', function (Blueprint $t) {
            $t->dropIndex(['storage_id', 'stock_item_id']);   // sqlite will not drop a column that is still indexed
        });
        Schema::table('stock_ledger', function (Blueprint $t) {
            $t->dropConstrainedForeignId('storage_id');
        });
        foreach (['stock_balances', 'supplier_products', 'item_barcodes', 'packing_units', 'stock_levels'] as $x) {
            Schema::dropIfExists($x);
        }
        Schema::table('stock_items', function (Blueprint $t) {
            $t->dropUnique(['quick_code']);
        });
        Schema::table('stock_items', function (Blueprint $t) {
            $t->dropConstrainedForeignId('stock_group_id');
            $t->dropConstrainedForeignId('accounting_category_id');
            $t->dropColumn(['item_type', 'tax_code', 'quick_code', 'full_name', 'foreign_name', 'description', 'markup_pct', 'fixed_price', 'shelf_life_hours', 'unit_weight_kg', 'sold_by_weight', 'estimated_cost_cents', 'cold_loss_pct', 'heat_loss_pct', 'allergen_ids', 'tag_ids']);
        });
        foreach (['tags', 'tag_groups', 'allergen_groups', 'stock_groups', 'accounting_categories', 'storage_responsibles', 'storages'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
