<?php

use App\Support\ChartDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Adds the standard Kenyan chart of accounts to books that were set up before it existed. Nothing existing is renamed or moved. */
return new class extends Migration
{
    public function up(): void
    {
        $cf = DB::table('cf_items')->pluck('id', 'code');
        $now = now();
        foreach (ChartDefaults::ACCOUNTS as $key => [$code, $name, $type, $class, $cfCode]) {
            if (DB::table('gl_accounts')->where('system_key', $key)->exists()) {
                continue;
            }
            $use = $code;
            for ($i = 1; DB::table('gl_accounts')->where('code', $use)->exists(); $i++) {
                $use = $code.'.'.$i;
            }
            DB::table('gl_accounts')->insert(['code' => $use, 'name' => $name, 'type' => $type, 'class' => $class, 'system_key' => $key, 'cf_item_id' => $cfCode ? ($cf[$cfCode] ?? null) : null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
    }
};
