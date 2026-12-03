<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Stock taking is set up first: for each site and shift, how many counts must be done and who is responsible for them.
        Schema::create('stock_take_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);                                   // the shift: Opening, Lunch, Closing ...
            $t->foreignId('storage_id')->nullable()->constrained('storages')->nullOnDelete();   // blank = the whole site
            $t->string('starts_at', 5);                               // site-local HH:MM; an end at or before the start runs past midnight
            $t->string('ends_at', 5);
            $t->string('days', 20)->default('1,2,3,4,5,6,7');         // 1 Monday .. 7 Sunday
            $t->unsignedTinyInteger('takes')->default(1);             // counts required in each shift
            $t->boolean('is_active')->default(true);
            $t->string('notes', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['site_id', 'is_active']);
        });
        Schema::create('stock_take_rule_users', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_take_rule_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->unique(['stock_take_rule_id', 'user_id']);
        });
        Schema::table('stock_counts', function (Blueprint $t) {
            $t->foreignId('stock_take_rule_id')->nullable()->constrained('stock_take_rules')->nullOnDelete();
            $t->date('take_date')->nullable();                        // the shift's date at the site (a night shift belongs to the day it started)
            $t->index(['stock_take_rule_id', 'take_date']);
        });
    }

    public function down(): void
    {
        Schema::table('stock_counts', function (Blueprint $t) {
            $t->dropIndex(['stock_take_rule_id', 'take_date']);   // sqlite will not drop a column that is still indexed
        });
        Schema::table('stock_counts', function (Blueprint $t) {
            $t->dropConstrainedForeignId('stock_take_rule_id');
            $t->dropColumn('take_date');
        });
        Schema::dropIfExists('stock_take_rule_users');
        Schema::dropIfExists('stock_take_rules');
    }
};
