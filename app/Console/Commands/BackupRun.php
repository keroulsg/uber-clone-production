<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/** Database dump with a checksum, retention and an optional off-server copy. Read-only on the database. */
class BackupRun extends Command
{
    protected $signature = 'backup:run {--verify : Check the dump right after writing it}';

    protected $description = 'Dump the database to storage/app/backups (gzip + sha256), prune old dumps, optionally copy to BACKUP_DISK';

    public function handle(): int
    {
        $dir = storage_path('app/'.config('backup.path'));
        if (! is_dir($dir) && ! mkdir($dir, 0750, true) && ! is_dir($dir)) {
            $this->error('Cannot create '.$dir);

            return self::FAILURE;
        }
        $name = 'go-'.now()->format('Ymd-His').'.sql.gz';
        $file = $dir.'/'.$name;
        $driver = config('database.default');
        $conn = config("database.connections.$driver");

        try {
            if ($conn['driver'] === 'pgsql') {
                $env = ['PGPASSWORD' => (string) ($conn['password'] ?? '')];
                $cmd = [config('backup.pg_dump'), '--no-owner', '--no-privileges', '-h', (string) $conn['host'], '-p', (string) ($conn['port'] ?? 5432), '-U', (string) $conn['username'], (string) $conn['database']];
                $p = new Process($cmd, null, $env, null, 600);
                $p->run();
                if (! $p->isSuccessful()) {
                    throw new \RuntimeException('pg_dump failed: '.trim($p->getErrorOutput()));
                }
                file_put_contents($file, gzencode($p->getOutput(), 6));
            } elseif ($conn['driver'] === 'sqlite') {
                $tmp = $dir.'/.tmp-'.$name.'.db';
                @unlink($tmp);
                DB::connection($driver)->statement("VACUUM INTO '".str_replace("'", "''", $tmp)."'");
                file_put_contents($file, gzencode(file_get_contents($tmp), 6));
                @unlink($tmp);
            } else {
                throw new \RuntimeException('Unsupported database driver '.$conn['driver']);
            }
        } catch (\Throwable $e) {
            @unlink($file);
            $this->error($e->getMessage());
            \Log::channel('security')->error('backup_failed: '.$e->getMessage());

            return self::FAILURE;
        }

        file_put_contents($file.'.sha256', hash_file('sha256', $file)."  $name\n");
        chmod($file, 0640);
        $this->info("Wrote $name (".number_format(filesize($file) / 1024, 1).' KB)');

        if ($this->option('verify') && ! $this->verifyFile($file)) {
            return self::FAILURE;
        }

        if ($disk = config('backup.disk')) {
            Storage::disk($disk)->put('backups/'.$name, file_get_contents($file));
            Storage::disk($disk)->put('backups/'.$name.'.sha256', file_get_contents($file.'.sha256'));
            $this->info("Copied to disk '$disk'");
        }

        $cutoff = now()->subDays(config('backup.keep_days'))->getTimestamp();
        foreach (glob($dir.'/go-*.sql.gz') ?: [] as $old) {
            if (filemtime($old) < $cutoff) {
                @unlink($old);
                @unlink($old.'.sha256');
                $this->line('Pruned '.basename($old));
            }
        }

        return self::SUCCESS;
    }

    public static function verifyFile(string $file): bool
    {
        $sumFile = $file.'.sha256';
        if (! is_file($file) || ! is_file($sumFile)) {
            return false;
        }
        if (strtok((string) file_get_contents($sumFile), ' ') !== hash_file('sha256', $file)) {
            return false;
        }
        $raw = @gzdecode((string) file_get_contents($file));

        return $raw !== false && strlen($raw) > 0;
    }
}
