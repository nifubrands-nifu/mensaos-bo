<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per site and day: the weather forecast for coming days, replaced by what actually happened once the day is past.
        Schema::create('weather_days', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->date('day');
            $t->smallInteger('code')->nullable();          // WMO weather code
            $t->decimal('temp_max', 5, 1)->nullable();
            $t->decimal('temp_min', 5, 1)->nullable();
            $t->decimal('rain_mm', 6, 1)->default(0);
            $t->decimal('wind_kph', 5, 1)->nullable();
            $t->string('category', 12);                    // fair, hot, cold, rain, storm
            $t->boolean('is_past')->default(false);
            $t->timestamp('fetched_at')->nullable();
            $t->timestamps();
            $t->unique(['site_id', 'day']);
        });

        // What the forecast said for a site and day, kept so it can be compared with what happened and learned from.
        Schema::create('forecast_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->date('day');                               // the day forecast
            $t->date('made_on');                           // when the forecast was made
            $t->string('source', 10)->default('live');     // live or backtest
            $t->integer('covers')->default(0);
            $t->bigInteger('sales_cents')->default(0);
            $t->integer('orders')->default(0);
            $t->bigInteger('sales_lo_cents')->default(0);
            $t->bigInteger('sales_hi_cents')->default(0);
            $t->integer('raw_covers')->default(0);         // before the learned correction, so learning never feeds on itself
            $t->bigInteger('raw_sales_cents')->default(0);
            $t->integer('raw_orders')->default(0);
            $t->string('confidence', 8)->nullable();
            $t->string('weather', 12)->nullable();
            $t->decimal('weather_pct', 5, 1)->default(0);
            $t->decimal('learn_sales_pct', 5, 1)->default(0);
            $t->decimal('learn_covers_pct', 5, 1)->default(0);
            $t->timestamps();
            $t->unique(['site_id', 'day', 'made_on']);
            $t->index(['site_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forecast_snapshots');
        Schema::dropIfExists('weather_days');
    }
};
