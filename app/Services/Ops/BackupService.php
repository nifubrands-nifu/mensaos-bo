<?php

namespace App\Services\Ops;

use App\Models\BackupRecord;
use App\Models\User;
use App\Services\Audit;
use App\Support\ApiError;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Logical, encrypted backups of every table (portable between SQLite and MySQL), with a manifest of row counts and a checksum.
 *
 * File format: one line per chunk, each line = Crypt::encryptString(json {t: table, rows: [...]}), encrypted with the app key.
 * A backup record is only "ok" when the file was written and read back; "verified" means it was proven restorable:
 *   - integrity: checksum matches, every chunk decrypts and the row counts equal the manifest;
 *   - restore:   the data was loaded into a scratch SQLite database built by the migrations and the counts matched.
 * Keep the APP_KEY safe and separate from the backups: without it they cannot be read.
 */
class BackupService
{
    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    /** @return list<string> */
    public function tables(): array
    {
        $skip = (array) config('backoffice.ops.skip_tables');

        return collect(Schema::getTables())->pluck('name')->reject(fn ($t) => in_array($t, $skip, true) || str_starts_with($t, 'sqlite_'))->sort()->values()->all();
    }

    public function create(?User $by): BackupRecord
    {
        if ($by) {
            $this->need($by, 'ops.manage');
        }
        $rec = BackupRecord::create(['status' => 'failed', 'created_by' => $by?->id, 'message' => 'Started']);
        $rel = trim((string) config('backoffice.ops.backup_dir'), '/').'/backup-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(6)).'.mentorbak';
        $disk = Storage::disk('local');
        try {
            $disk->makeDirectory(dirname($rel));
            $full = $disk->path($rel);
            $fh = fopen($full, 'wb');
            if (! $fh) {
                throw new \RuntimeException('The backup file could not be created.');
            }
            $manifest = [];
            foreach ($this->tables() as $t) {
                $manifest[$t] = 0;
                $buf = [];
                foreach (DB::table($t)->cursor() as $row) {
                    $buf[] = (array) $row;
                    $manifest[$t]++;
                    if (count($buf) >= 500) {
                        $this->put($fh, $t, $buf);
                        $buf = [];
                    }
                }
                if ($buf) {
                    $this->put($fh, $t, $buf);
                }
            }
            fclose($fh);
            $sum = hash_file('sha256', $full);
            // A small sidecar so a backup can be restored into an EMPTY database that has no backup_records yet.
            file_put_contents($full.'.meta.json', json_encode(['checksum' => $sum, 'bytes' => filesize($full), 'manifest' => $manifest, 'created_at' => now()->toIso8601String()]));
            $rec->update(['status' => 'ok', 'path' => $rel, 'bytes' => filesize($full), 'checksum' => $sum, 'manifest' => $manifest, 'message' => 'Written and checksummed.']);
            $this->offsite($rec);
        } catch (Throwable $e) {
            if (isset($fh) && is_resource($fh)) {
                fclose($fh);
            }
            @$disk->delete($rel);
            $rec->update(['status' => 'failed', 'path' => null, 'message' => mb_substr(Redactor::text($e->getMessage()), 0, 255)]);
        }
        Audit::record('backup.created', 'backup', $rec->id, null, ['status' => $rec->status, 'bytes' => $rec->bytes], null, null, $by?->id);

        return $rec->refresh();
    }

    private function put($fh, string $table, array $rows): void
    {
        fwrite($fh, Crypt::encryptString(json_encode(['t' => $table, 'rows' => $rows], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))."\n");
    }

    private function offsite(BackupRecord $rec): void
    {
        $name = config('backoffice.ops.backup_offsite_disk');
        if (! $name) {
            return;
        }
        try {
            $in = fopen(Storage::disk('local')->path($rec->path), 'rb');
            Storage::disk($name)->put($rec->path, $in);
            is_resource($in) && fclose($in);
            Storage::disk($name)->put($rec->path.'.meta.json', (string) file_get_contents(Storage::disk('local')->path($rec->path.'.meta.json')));
            $copy = Storage::disk($name)->exists($rec->path) && Storage::disk($name)->size($rec->path) === (int) $rec->bytes;
            $rec->update(['offsite_ok' => $copy, 'message' => $copy ? 'Written, checksummed and copied off-site.' : 'The off-site copy is incomplete.']);
        } catch (Throwable $e) {
            $rec->update(['offsite_ok' => false, 'message' => 'Off-site copy failed: '.mb_substr(Redactor::text($e->getMessage()), 0, 180)]);
        }
    }

    /** Read a backup back: checksum, decrypt every chunk, count rows. @return array{ok: bool, message: string, counts: array<string, int>} */
    public function readCounts(BackupRecord $rec, ?callable $sink = null): array
    {
        $disk = Storage::disk('local');
        if ($rec->status !== 'ok' || ! $rec->path || ! $disk->exists($rec->path)) {
            return ['ok' => false, 'message' => 'The backup file is missing.', 'counts' => []];
        }
        $full = $disk->path($rec->path);
        if (! hash_equals((string) $rec->checksum, hash_file('sha256', $full))) {
            return ['ok' => false, 'message' => 'The file does not match its checksum: it was changed or damaged.', 'counts' => []];
        }
        $counts = [];
        $fh = fopen($full, 'rb');
        try {
            while (($line = fgets($fh)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $chunk = json_decode(Crypt::decryptString($line), true, 512, JSON_THROW_ON_ERROR);
                $counts[$chunk['t']] = ($counts[$chunk['t']] ?? 0) + count($chunk['rows']);
                $sink && $sink($chunk['t'], $chunk['rows']);
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'The file could not be read with this application key.', 'counts' => $counts];
        } finally {
            fclose($fh);
        }
        foreach ((array) $rec->manifest as $t => $n) {
            if (($counts[$t] ?? 0) !== (int) $n) {
                return ['ok' => false, 'message' => 'Row count differs for '.$t.': expected '.$n.', found '.($counts[$t] ?? 0).'.', 'counts' => $counts];
            }
        }

        return ['ok' => true, 'message' => 'Checksum, decryption and '.count($counts).' table counts all match.', 'counts' => $counts];
    }

    public function verify(User $by, BackupRecord $rec): BackupRecord
    {
        $this->need($by, 'ops.manage');
        $r = $this->readCounts($rec);
        $rec->update(['verified_at' => now(), 'verified_ok' => $r['ok'], 'verified_how' => 'integrity', 'verified_message' => mb_substr($r['message'], 0, 255)]);
        Audit::record('backup.verified', 'backup', $rec->id, null, ['ok' => $r['ok'], 'how' => 'integrity'], $r['message']);

        return $rec->refresh();
    }

    /** The real drill: build an empty database from the migrations, load the backup into it, compare the counts. */
    public function restoreDrill(User $by, BackupRecord $rec): BackupRecord
    {
        $this->need($by, 'ops.manage');
        $tmp = tempnam(sys_get_temp_dir(), 'drill');
        $ok = false;
        $msg = '';
        try {
            config(['database.connections.drill' => ['driver' => 'sqlite', 'database' => $tmp, 'prefix' => '', 'foreign_key_constraints' => false]]);
            DB::purge('drill');
            $code = Artisan::call('migrate', ['--database' => 'drill', '--force' => true]);
            if ($code !== 0) {
                throw new \RuntimeException('The migrations could not build an empty database.');
            }
            $c = DB::connection('drill');
            $loaded = [];
            foreach (array_keys((array) $rec->manifest) as $t) {
                $c->table($t)->delete();                   // a migration may have seeded rows; the backup is the truth
            }
            $r = $this->readCounts($rec, function (string $t, array $rows) use ($c, &$loaded) {
                foreach (array_chunk($rows, max(1, intdiv(900, max(1, count($rows[0] ?? [1]))))) as $part) {
                    $c->table($t)->insert($part);
                }
                $loaded[$t] = ($loaded[$t] ?? 0) + count($rows);
            });
            if (! $r['ok']) {
                throw new \RuntimeException($r['message']);
            }
            foreach ((array) $rec->manifest as $t => $n) {
                if ($c->table($t)->count() !== (int) $n) {
                    throw new \RuntimeException('After restoring, '.$t.' has '.$c->table($t)->count().' rows instead of '.$n.'.');
                }
            }
            $ok = true;
            $msg = 'Restored into an empty database: '.count((array) $rec->manifest).' tables, all row counts match.';
        } catch (Throwable $e) {
            $msg = 'Restore drill failed: '.mb_substr(Redactor::text($e->getMessage()), 0, 200);
        } finally {
            DB::purge('drill');
            @unlink($tmp);
        }
        $rec->update(['verified_at' => now(), 'verified_ok' => $ok, 'verified_how' => 'restore', 'verified_message' => mb_substr($msg, 0, 255)]);
        Audit::record('backup.restore_drill', 'backup', $rec->id, null, ['ok' => $ok], $msg);

        return $rec->refresh();
    }

    /** A record for a file that has no row (fresh database): from its sidecar. The file must be under storage/app/private. */
    public function recordFromFile(string $relative): ?BackupRecord
    {
        $disk = Storage::disk('local');
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if (str_contains($relative, '..') || ! $disk->exists($relative) || ! $disk->exists($relative.'.meta.json')) {
            return null;
        }
        $m = json_decode((string) $disk->get($relative.'.meta.json'), true);
        if (! is_array($m) || empty($m['checksum']) || ! is_array($m['manifest'] ?? null)) {
            return null;
        }

        return new BackupRecord(['status' => 'ok', 'path' => $relative, 'bytes' => (int) ($m['bytes'] ?? 0), 'checksum' => $m['checksum'], 'manifest' => $m['manifest']]);
    }

    /** Load a backup into a database connection (default: the live one). Wipes the backed-up tables first. @return array{ok: bool, message: string} */
    public function restoreInto(BackupRecord $rec, ?string $connection = null): array
    {
        $c = DB::connection($connection);
        $check = $this->readCounts($rec);                   // never wipe anything for a file that cannot be read in full
        if (! $check['ok']) {
            return ['ok' => false, 'message' => $check['message']];
        }
        $driver = $c->getDriverName();
        try {
            $driver === 'mysql' || $driver === 'mariadb' ? $c->statement('SET FOREIGN_KEY_CHECKS=0') : null;
            $c->transaction(function () use ($c, $rec, $driver) {
                $driver === 'sqlite' ? $c->statement('PRAGMA defer_foreign_keys = ON') : null;   // rows may arrive before the rows they point to
                foreach (array_keys((array) $rec->manifest) as $t) {
                    $c->table($t)->delete();
                }
                $failure = null;
                $read = $this->readCounts($rec, function (string $t, array $rows) use ($c, &$failure) {
                    if ($failure) {
                        return;
                    }
                    try {
                        foreach (array_chunk($rows, max(1, intdiv(900, max(1, count($rows[0] ?? [1]))))) as $part) {
                            $c->table($t)->insert($part);
                        }
                    } catch (Throwable $e) {
                        $failure = $e;   // readCounts swallows what the sink throws, so it is raised here instead
                    }
                });
                if ($failure) {
                    throw $failure;
                }
                if (! $read['ok']) {
                    throw new \RuntimeException($read['message']);
                }
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Restore failed and was rolled back: '.mb_substr(Redactor::text($e->getMessage()), 0, 200)];
        } finally {
            $driver === 'mysql' || $driver === 'mariadb' ? $c->statement('SET FOREIGN_KEY_CHECKS=1') : null;
        }

        return ['ok' => true, 'message' => 'Restored '.count((array) $rec->manifest).' tables.'];
    }

    /** Delete backups older than the retention period, but never the newest good one, the newest verified one, or go below the minimum kept. @return int number pruned */
    public function prune(?User $by): int
    {
        if ($by) {
            $this->need($by, 'ops.manage');
        }
        $days = (int) config('backoffice.ops.backup_retention_days');
        $min = (int) config('backoffice.ops.backup_keep_min');
        $good = BackupRecord::where('status', 'ok')->whereNull('pruned_at')->orderByDesc('id')->get();
        $protect = collect([$good->first()?->id, BackupRecord::where('verified_ok', true)->whereNull('pruned_at')->orderByDesc('verified_at')->value('id')])->filter()->all();
        $n = 0;
        foreach ($good->slice($min) as $rec) {
            if ($rec->created_at->gt(now()->subDays($days)) || in_array($rec->id, $protect, true)) {
                continue;
            }
            Storage::disk('local')->delete([$rec->path, $rec->path.'.meta.json']);
            if ($off = config('backoffice.ops.backup_offsite_disk')) {
                try {
                    Storage::disk($off)->delete($rec->path);
                } catch (Throwable $e) {
                }
            }
            $rec->update(['pruned_at' => now()]);
            $n++;
        }
        if ($n) {
            Audit::record('backup.pruned', 'backup', null, null, ['count' => $n], null, null, $by?->id);
        }

        return $n;
    }
}
