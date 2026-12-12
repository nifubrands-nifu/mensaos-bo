<?php

namespace Database\Seeders\Deep;

use App\Models\Setting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The deep demo layer: recipes and production, stock movements, sales and till activity, finance and fixed assets, HR and CRM. Runs on top of
 * DemoDataSeeder (php artisan demo:deep). Each section runs once (a marker per section) and is isolated, so a failing table is reported and
 * skipped, never fatal. `php artisan demo:coverage` lists every table and how many rows it holds.
 */
class DeepDemoSeeder extends Seeder
{
    /** @var list<class-string<Section>> */
    public const SECTIONS = [RecipesSection::class, StockSection::class, SalesSection::class, FinanceSection::class, PeopleSection::class, OperationsSection::class];

    public function run(?bool $force = null): void
    {
        $c = new Ctx($this->command);
        // One person makes and approves everything here, so the "second approver" rule is lifted while the demo loads and put back after.
        $second = Setting::get('require_second_approver');
        Setting::put('require_second_approver', false);
        try {
            $this->sections($c, $force);
        } finally {
            Setting::put('require_second_approver', $second ?? false);
        }
        $this->report($c);
    }

    private function sections(Ctx $c, ?bool $force): void
    {
        foreach (self::SECTIONS as $class) {
            if (! class_exists($class)) {
                $c->info('  (section '.class_basename($class).' not installed)');
                continue;
            }
            $key = 'demo_deep_'.$class::key();
            if (! $force && Setting::get($key)) {
                $c->info("  {$class::key()}: already loaded.");
                continue;
            }
            $before = $c->rows;
            $failed = count($c->failures);
            try {
                $class::run($c);
            } catch (\Throwable $e) {
                $c->failures[] = $class::key().': '.$e->getMessage();
                $c->cmd?->warn("  ! {$class::key()} stopped: ".$e->getMessage());
            }
            // A section that skipped something is not marked done, so running the command again retries it (finished parts are skipped).
            count($c->failures) === $failed && Setting::put($key, now()->toDateTimeString());
            $c->info("  {$class::key()}: ".($c->rows - $before).' rows added.');
        }
    }

    private function report(Ctx $c): void
    {
        $this->command?->info('Deep demo done'.($c->failures ? ' with '.count($c->failures).' skipped block(s).' : '.'));
        foreach ($c->failures as $f) {
            $this->command?->line('   - '.$f);
        }
    }

    /** @return list<array{table: string, rows: int}> */
    public static function coverage(): array
    {
        $out = [];
        foreach (Schema::getTables() as $t) {
            $n = $t['name'];
            if (in_array($n, ['migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'], true)) {
                continue;
            }
            $out[] = ['table' => $n, 'rows' => (int) DB::table($n)->count()];
        }
        usort($out, fn ($a, $b) => [$a['rows'] > 0, $a['table']] <=> [$b['rows'] > 0, $b['table']]);

        return $out;
    }
}
