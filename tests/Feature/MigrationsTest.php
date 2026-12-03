<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Phase 8: migrations must run on an empty database, roll back cleanly and stay compatible with tills that still run the old release. */
class MigrationsTest extends TestCase
{
    /** @return list<string> */
    private function files(): array
    {
        return glob(database_path('migrations/*.php'));
    }

    public function test_every_migration_can_be_undone(): void
    {
        foreach ($this->files() as $f) {
            $this->assertMatchesRegularExpression('/function\s+down\s*\(/', (string) file_get_contents($f), basename($f).' has no down()');
        }
    }

    public function test_migrations_only_expand_they_never_remove_or_rename_what_an_older_release_uses(): void
    {
        // Old tills and an old Back Office release may run beside the new one during a rollout. Removing or renaming a column or table in up()
        // breaks them. Do it in a later release, after nothing reads it (the "contract" step), and say so with: // contract-ok
        foreach ($this->files() as $f) {
            $src = (string) file_get_contents($f);
            if (! preg_match('/function\s+up\s*\([^)]*\)[^{]*\{(.*?)\n    \}\s*\n\s*public function down/s', $src, $m)) {
                continue;
            }
            foreach (explode("\n", $m[1]) as $line) {
                if (preg_match('/dropColumn|dropIfExists|renameColumn|->drop\(|->rename\(|dropForeign|Schema::drop\(|Schema::rename\(/', $line) && ! str_contains($line, 'contract-ok')) {
                    $this->fail(basename($f).' removes or renames something in up(): '.trim($line));
                }
            }
        }
        $this->assertTrue(true);
    }

    public function test_all_migrations_build_an_empty_database_and_roll_back_to_nothing(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mig');
        try {
            config(['database.connections.scratch' => ['driver' => 'sqlite', 'database' => $tmp, 'prefix' => '', 'foreign_key_constraints' => true]]);
            DB::purge('scratch');
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'scratch', '--force' => true]), Artisan::output());
            $tables = collect(Schema::connection('scratch')->getTables())->pluck('name');
            foreach (['sales', 'sale_refunds', 'integrations', 'backup_records', 'golive_defects'] as $t) {
                $this->assertTrue($tables->contains($t), "$t was not created");
            }
            $this->assertSame(0, Artisan::call('migrate:rollback', ['--database' => 'scratch', '--force' => true, '--step' => 1000]), Artisan::output());
            $left = collect(Schema::connection('scratch')->getTables())->pluck('name')->reject(fn ($t) => in_array($t, ['migrations', 'sqlite_sequence', 'sessions', 'jobs', 'job_batches', 'failed_jobs'], true))->values()->all();
            $this->assertSame([], $left, 'Tables left after rolling everything back: '.implode(', ', $left));
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'scratch', '--force' => true]), 'The migrations cannot run again after a rollback: '.Artisan::output());
        } finally {
            DB::purge('scratch');
            @unlink($tmp);
        }
    }

    public function test_the_legacy_refunded_amounts_are_carried_over_as_refund_rows(): void
    {
        [$site] = $this->site('MIG');
        DB::table('sale_payments')->insert(['site_id' => $site->id, 'pos_payment_id' => 77, 'pos_order_id' => 9, 'amount_cents' => 1000, 'refunded_cents' => 300]);
        DB::table('sale_refunds')->delete();
        $m = require database_path('migrations/2027_03_01_000002_sale_refunds.php');
        \Illuminate\Support\Facades\Schema::drop('sale_refunds');
        $m->up();
        $row = DB::table('sale_refunds')->where('pos_payment_id', 77)->first();
        $this->assertSame(-77, (int) $row->pos_refund_id);
        $this->assertSame(300, (int) $row->amount_cents);
    }
}
