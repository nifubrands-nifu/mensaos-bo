<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', fn (Blueprint $t) => $t->string('code', 4)->nullable()->unique());   // 1 to 4 digits; the front of an employee number: 1001-1
        $n = 1000;
        foreach (DB::table('departments')->orderBy('id')->pluck('id') as $id) {
            DB::table('departments')->where('id', $id)->update(['code' => (string) ++$n]);
        }
        Schema::table('shifts', fn (Blueprint $t) => $t->string('cashier_code', 40)->nullable());          // the cashier's staff number, as the POS knows them
    }

    public function down(): void
    {
        Schema::table('shifts', fn (Blueprint $t) => $t->dropColumn('cashier_code'));
        Schema::table('departments', function (Blueprint $t) {
            $t->dropUnique(['code']);
            $t->dropColumn('code');
        });
    }
};
