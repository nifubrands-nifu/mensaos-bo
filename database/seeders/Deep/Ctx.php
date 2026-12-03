<?php

namespace Database\Seeders\Deep;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared helper for the deep demo sections. Every insert drops columns the table does not have and stamps created_at/updated_at, so a schema
 * change can never crash a section; `step()` isolates each block so one failing table never stops the rest.
 */
class Ctx
{
    /** @var array<string, list<string>> */
    private array $cols = [];

    /** @var list<string> */
    public array $failures = [];

    public int $rows = 0;

    public function __construct(public readonly ?\Illuminate\Console\Command $cmd = null)
    {
        mt_srand(4049);
    }

    public function has(string $table): bool
    {
        return Schema::hasTable($table);
    }

    public function count(string $table): int
    {
        return $this->has($table) ? (int) DB::table($table)->count() : 0;
    }

    /** Insert one row (arrays are JSON-encoded, unknown columns dropped) and return its id. */
    public function ins(string $table, array $row): int
    {
        $cols = $this->cols[$table] ??= Schema::getColumnListing($table);
        $now = now();
        foreach (['created_at', 'updated_at'] as $c) {
            if (in_array($c, $cols, true) && ! array_key_exists($c, $row)) {
                $row[$c] = $now;
            }
        }
        foreach ($row as $k => $v) {
            if (is_array($v)) {
                $row[$k] = json_encode($v);
            } elseif ($v instanceof \DateTimeInterface) {
                $row[$k] = Carbon::instance($v)->toDateTimeString();
            }
        }
        $this->rows++;
        $data = array_intersect_key($row, array_flip($cols));
        if (in_array('id', $cols, true)) {
            return (int) DB::table($table)->insertGetId($data);
        }
        DB::table($table)->insert($data);

        return 0;
    }

    /** Insert unless a row matching $where exists; returns the id either way (0 when the table has no id). */
    public function once(string $table, array $where, array $row = []): int
    {
        $id = DB::table($table)->where($where)->value('id');

        return $id ? (int) $id : $this->ins($table, $where + $row);
    }

    /** Run a block isolated in its own transaction: a failure is recorded and printed, the rest carries on. */
    public function step(string $name, callable $fn): void
    {
        try {
            DB::transaction($fn);
        } catch (\Throwable $e) {
            $this->failures[] = $name.': '.mb_substr($e->getMessage(), 0, 300);
            $this->cmd?->warn("  ! $name skipped: ".mb_substr($e->getMessage(), 0, 160));
        }
    }

    public function info(string $m): void
    {
        $this->cmd?->info($m);
    }

    // ---------------------------------------------------------------- common lookups

    public function owner(): int
    {
        return (int) (DB::table('users')->where('role', 'owner')->orderBy('id')->value('id') ?: DB::table('users')->orderBy('id')->value('id'));
    }

    /** @return list<int> */
    public function siteIds(): array
    {
        return DB::table('sites')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    public function site(int $i = 0): int
    {
        return $this->siteIds()[$i] ?? $this->siteIds()[0];
    }

    /** A date n days ago (Y-m-d). */
    public function day(int $ago): string
    {
        return now()->subDays($ago)->toDateString();
    }

    public function at(int $daysAgo, int $hour = 12, int $min = 0): string
    {
        return now()->subDays($daysAgo)->setTime($hour, $min)->toDateTimeString();
    }

    /** Seeded random pick, so every run produces the same demo. */
    public function pick(array $a): mixed
    {
        return $a[mt_rand(0, count($a) - 1)];
    }

    public function between(int $a, int $b): int
    {
        return mt_rand($a, $b);
    }

    /** @return list<int> ids of a table (optionally limited) */
    public function ids(string $table, int $limit = 50): array
    {
        return $this->has($table) ? DB::table($table)->orderBy('id')->limit($limit)->pluck('id')->map(fn ($i) => (int) $i)->all() : [];
    }
}
