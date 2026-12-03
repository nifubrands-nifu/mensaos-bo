<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipe_versions', function (Blueprint $t) {
            $t->id();
            $t->string('scope_key', 80);                                  // menu:<sku lower> or stock:<id>
            $t->string('scope', 10);                                      // menu | stock
            $t->string('item_sku', 60)->nullable();
            $t->foreignId('stock_item_id')->nullable()->constrained()->cascadeOnDelete();
            $t->date('effective_from');
            $t->decimal('yield_qty', 14, 4)->nullable();                  // stock recipes: how much one batch of the lines makes (in the item's unit)
            $t->string('reason', 255)->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->unique(['scope_key', 'effective_from']);
        });

        Schema::table('recipe_lines', function (Blueprint $t) {
            $t->foreignId('recipe_version_id')->nullable()->after('id')->constrained('recipe_versions')->cascadeOnDelete();
        });
        Schema::table('recipe_lines', function (Blueprint $t) {
            $t->string('item_sku', 60)->nullable()->change();
        });

        // existing recipes become version 1, in force since the beginning
        foreach (DB::table('recipe_lines')->whereNotNull('item_sku')->select('item_sku')->distinct()->pluck('item_sku') as $sku) {
            $id = DB::table('recipe_versions')->insertGetId(['scope_key' => 'menu:'.mb_strtolower($sku), 'scope' => 'menu', 'item_sku' => $sku, 'effective_from' => '2000-01-01', 'reason' => 'Existing recipe', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('recipe_lines')->where('item_sku', $sku)->update(['recipe_version_id' => $id]);
        }

        Schema::table('stock_items', function (Blueprint $t) {
            $t->json('nutrition')->nullable();                            // per 100 g or ml: kcal, protein_g, fat_g, carb_g
        });

        Schema::create('production_orders', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 12);                                       // production | cooking | apportion
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('storage_id')->constrained('storages');
            $t->string('status', 10)->default('posted');                  // posted | voided
            $t->string('idem', 80)->nullable()->unique();
            $t->foreignId('recipe_version_id')->nullable()->constrained('recipe_versions')->nullOnDelete();
            $t->string('note', 255)->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason', 255)->nullable();
            $t->timestamps();
            $t->index(['site_id', 'created_at']);
        });

        Schema::create('production_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('production_order_id')->constrained()->cascadeOnDelete();
            $t->string('direction', 3);                                   // in = consumed, out = produced
            $t->foreignId('stock_item_id')->constrained();
            $t->decimal('qty', 14, 3);
            $t->decimal('unit_cost_cents', 14, 4)->nullable();            // snapshot at posting
            $t->decimal('share_pct', 7, 3)->nullable();                   // apportion: share of the cost
        });

        Schema::create('stock_substitutions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('storage_id')->constrained('storages');
            $t->foreignId('original_item_id')->constrained('stock_items');
            $t->foreignId('substitute_item_id')->constrained('stock_items');
            $t->decimal('original_qty', 14, 3);                           // what the recipe called for
            $t->decimal('substitute_qty', 14, 3);                         // what was really used
            $t->string('reason', 255);
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_substitutions');
        Schema::dropIfExists('production_lines');
        Schema::dropIfExists('production_orders');
        Schema::table('stock_items', fn (Blueprint $t) => $t->dropColumn('nutrition'));
        Schema::table('recipe_lines', fn (Blueprint $t) => $t->dropConstrainedForeignId('recipe_version_id'));
        Schema::dropIfExists('recipe_versions');
    }
};
