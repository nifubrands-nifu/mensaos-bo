<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_reports', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('type', 30);                                   // one of StockReportService::TYPES
            $t->json('params')->nullable();                           // site, storage, days, item filters (dates are chosen when it runs)
            $t->json('columns')->nullable();                          // null = all columns
            $t->string('sort_col', 40)->nullable();
            $t->string('sort_dir', 4)->default('asc');
            $t->boolean('shared')->default(false);
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_reports');
    }
};
