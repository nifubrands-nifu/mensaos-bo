<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waiter_teams', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('name', 60);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['site_id', 'name']);
        });
        // A waiter is in one team at a time.
        Schema::create('waiter_team_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('team_id')->constrained('waiter_teams')->cascadeOnDelete();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->timestamps();
            $t->unique('employee_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waiter_team_members');
        Schema::dropIfExists('waiter_teams');
    }
};
