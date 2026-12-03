<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per ingredient line: its own preparation and cooking loss (blank = the stock item's cold/heat loss), and whether it is packaging.
        Schema::table('recipe_lines', function (Blueprint $t) {
            $t->decimal('prep_loss_pct', 6, 2)->nullable();
            $t->decimal('cook_loss_pct', 6, 2)->nullable();
            $t->boolean('is_packaging')->default(false);
        });

        // Costing sheet settings for a menu item (and size; '' = every size).
        Schema::create('recipe_costing', function (Blueprint $t) {
            $t->id();
            $t->string('item_sku', 60);
            $t->string('size', 40)->default('');
            $t->decimal('portion_g', 10, 2)->nullable();                 // what one portion weighs on the plate
            $t->decimal('packaging_cents', 12, 2)->default(0);           // fixed packaging per portion (a box, a bag) not kept in stock
            $t->decimal('overhead_pct', 6, 2)->default(0);               // labour and overhead loading on top of ingredients
            $t->decimal('vat_pct', 6, 2)->default(0);                    // tax inside the selling price
            $t->decimal('target_food_cost_pct', 5, 2)->default(30);
            $t->string('note', 255)->nullable();
            $t->timestamps();
            $t->unique(['item_sku', 'size']);
        });

        // Every recalculation that changed a menu item's cost, so the trend and the alerts have history.
        Schema::create('recipe_cost_log', function (Blueprint $t) {
            $t->id();
            $t->string('item_sku', 60);
            $t->string('size', 40)->default('');
            $t->decimal('cost_cents', 14, 2);
            $t->decimal('price_cents', 14, 2)->nullable();
            $t->decimal('food_cost_pct', 7, 2)->nullable();
            $t->string('cause', 40);                                     // supplier_price | receipt | recipe | nightly | manual
            $t->string('detail', 255)->nullable();
            $t->boolean('alert')->default(false);
            $t->timestamp('created_at')->useCurrent();
            $t->index(['item_sku', 'size', 'id']);
        });

        Schema::create('prod_batches', function (Blueprint $t) {
            $t->id();
            $t->string('number', 40)->unique();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->foreignId('storage_id')->constrained('storages');            // ingredients come from here
            $t->foreignId('target_storage_id')->constrained('storages');     // finished goods go here
            $t->foreignId('stock_item_id')->constrained();                   // the finished good
            $t->foreignId('recipe_version_id')->nullable()->constrained('recipe_versions')->nullOnDelete();
            $t->string('status', 14)->default('planned');                    // planned | requisitioned | in_progress | completed | cancelled
            $t->date('planned_for')->nullable();
            $t->decimal('planned_qty', 14, 3);
            $t->decimal('expected_qty', 14, 3);                              // what the recipe says this much input should make
            $t->decimal('actual_qty', 14, 3)->nullable();                    // good finished goods
            $t->decimal('standard_unit_cost_cents', 14, 4)->nullable();      // recipe cost per unit when the order was made
            $t->decimal('material_cents', 16, 2)->default(0);
            $t->decimal('labour_cents', 16, 2)->default(0);
            $t->decimal('overhead_cents', 16, 2)->default(0);
            $t->decimal('waste_cents', 16, 2)->default(0);                   // value of what was lost; included in the total, so it is paid for by the good units
            $t->decimal('total_cents', 16, 2)->default(0);
            $t->decimal('unit_cost_cents', 14, 4)->nullable();
            $t->string('note', 255)->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['site_id', 'status']);
        });

        Schema::create('prod_batch_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('prod_batch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->constrained();
            $t->decimal('planned_qty', 14, 3);
            $t->decimal('issued_qty', 14, 3)->default(0);
            $t->decimal('returned_qty', 14, 3)->default(0);
            $t->decimal('wasted_qty', 14, 3)->default(0);
            $t->decimal('cost_cents', 16, 2)->default(0);                   // value issued less value returned
        });

        Schema::create('prod_batch_labour', function (Blueprint $t) {
            $t->id();
            $t->foreignId('prod_batch_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->string('name', 120);
            $t->unsignedInteger('minutes');
            $t->decimal('rate_cents_per_hour', 12, 2);
            $t->decimal('cost_cents', 14, 2);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('prod_batch_overheads', function (Blueprint $t) {
            $t->id();
            $t->foreignId('prod_batch_id')->constrained()->cascadeOnDelete();
            $t->string('label', 120);
            $t->decimal('amount_cents', 14, 2);
            $t->string('basis', 10)->default('manual');                      // manual | rate (added from the standing rates when the batch completes)
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('prod_batch_waste', function (Blueprint $t) {
            $t->id();
            $t->foreignId('prod_batch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('stock_item_id')->nullable()->constrained();     // blank = the semi-made or finished product itself
            $t->decimal('qty', 14, 3);
            $t->string('stage', 12);                                         // prep | cooking | handling | spoilage | other
            $t->string('reason', 255);
            $t->decimal('cost_cents', 14, 2)->default(0);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('prod_batch_transfers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('prod_batch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('from_storage_id')->constrained('storages');
            $t->foreignId('to_storage_id')->constrained('storages');
            $t->decimal('qty', 14, 3);
            $t->decimal('unit_cost_cents', 14, 4)->nullable();
            $t->string('note', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['prod_batch_transfers', 'prod_batch_waste', 'prod_batch_overheads', 'prod_batch_labour', 'prod_batch_lines', 'prod_batches', 'recipe_cost_log', 'recipe_costing'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('recipe_lines', fn (Blueprint $t) => $t->dropColumn(['prep_loss_pct', 'cook_loss_pct', 'is_packaging']));
    }
};
