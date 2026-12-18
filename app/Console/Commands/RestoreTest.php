<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Proves the newest backup can be opened and restored (SPEC 7.1). Without options it opens the
 * encrypted archive and checks the database dump and uploaded files are in it. With --load it also
 * loads the dump into a throw-away database (`<database>_restore_test`) with the mysql client and
 * drops it again. Every run is added to storage/logs/restore-tests.log (no personal data).
 */
class RestoreTest extends Command
{
    protected $signature = 'backup:restore-test {--load : also load the dump into a scratch database}';

    protected $description = 'Check that the newest backup can be opened and restored, and log the result';

    public function handle(): int
    {
        $disk = Storage::disk((string) config('backup.backup.destination.disks.0', 'backups'));
        $zips = collect($disk->allFiles())->filter(fn ($f) => str_ends_with($f, '.zip'))->sortByDesc(fn ($f) => $disk->lastModified($f))->values();
        if ($zips->isEmpty()) {
            return $this->finish(false, 'no backup archive found');
        }

        $archive = (string) $zips->first();
        $zip = new ZipArchive;
        if ($zip->open($disk->path($archive)) !== true) {
            return $this->finish(false, 'archive cannot be opened', $archive);
        }
        if ($password = config('backup.backup.password')) {
            $zip->setPassword((string) $password);
        }

        $dump = null;
        $files = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_ends_with($name, '.sql') || str_ends_with($name, '.sql.gz')) {
                $dump = $name;
            } elseif (! str_ends_with($name, '/')) {
                $files++;
            }
        }
        if ($dump === null) {
            return $this->finish(false, 'no database dump in the archive', $archive);
        }

        $sql = $zip->getFromName($dump);
        if ($sql === false || $sql === '') {
            return $this->finish(false, 'the database dump cannot be read (wrong archive password?)', $archive);
        }
        if (str_ends_with($dump, '.gz')) {
            $sql = (string) gzdecode($sql);
        }
        $tables = preg_match_all('/CREATE TABLE/i', $sql);
        $zip->close();

        if ($tables < 10) {
            return $this->finish(false, "the dump holds only {$tables} tables", $archive);
        }

        $note = "dump readable, {$tables} tables, {$files} other files";
        if ($this->option('load')) {
            $loaded = $this->loadIntoScratch($sql);
            if ($loaded !== null) {
                return $this->finish(false, $loaded, $archive);
            }
            $note .= ', loaded into a scratch database and dropped';
        }

        return $this->finish(true, $note, $archive);
    }

    /** @return string|null an error message, or null when the load worked */
    private function loadIntoScratch(string $sql): ?string
    {
        $conn = (array) config('database.connections.'.config('database.default'));
        $scratch = $conn['database'].'_restore_test';
        $bin = rtrim((string) ($conn['dump']['dump_binary_path'] ?? ''), '\\/');
        $mysql = ($bin !== '' ? $bin.DIRECTORY_SEPARATOR : '').'mysql';

        try {
            DB::statement("DROP DATABASE IF EXISTS `{$scratch}`");
            DB::statement("CREATE DATABASE `{$scratch}`");
        } catch (QueryException) {
            return "the database user may not create the scratch database {$scratch}; grant it access to that one database (see docs/HOSTING.md)";
        }

        $file = tempnam(sys_get_temp_dir(), 'restore-');
        file_put_contents((string) $file, $sql);
        $cmd = sprintf('"%s" -h%s -P%s -u%s %s %s < "%s" 2>&1', $mysql, $conn['host'], $conn['port'], $conn['username'],
            $conn['password'] !== '' ? '-p'.escapeshellarg((string) $conn['password']) : '', escapeshellarg($scratch), $file);
        exec($cmd, $out, $code);
        unlink((string) $file);

        $count = $code === 0 ? (int) DB::selectOne('select count(*) as c from information_schema.tables where table_schema = ?', [$scratch])->c : 0;
        DB::statement("DROP DATABASE IF EXISTS `{$scratch}`");

        return $code === 0 && $count > 0 ? null : 'the dump could not be loaded into a scratch database';
    }

    private function finish(bool $ok, string $note, ?string $archive = null): int
    {
        $line = sprintf("%s\t%s\t%s\t%s\n", now()->toDateTimeString(), $ok ? 'OK' : 'FAILED', $archive ?? '-', $note);
        file_put_contents(storage_path('logs/restore-tests.log'), $line, FILE_APPEND | LOCK_EX);
        $ok ? $this->info($note) : $this->error($note);

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
