<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A Back Office user can belong to an HR department; it travels to the tills with the staff list (the KDS uses it to find kitchen staff). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('users', 'department_id') || Schema::table('users', function (Blueprint $t) {
            $t->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropConstrainedForeignId('department_id');
        });
    }
};
