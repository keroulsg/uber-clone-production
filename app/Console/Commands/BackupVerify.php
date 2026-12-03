<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class BackupVerify extends Command
{
    protected $signature = 'backup:verify';

    protected $description = 'Check the newest backup: checksum matches, file decompresses, and it is not older than 26 hours';

    public function handle(): int
    {
        $files = glob(storage_path('app/'.config('backup.path')).'/go-*.sql.gz') ?: [];
        rsort($files);
        if (! $files) {
            $this->error('No backup found');

            return self::FAILURE;
        }
        $latest = $files[0];
        if (! BackupRun::verifyFile($latest)) {
            $this->error('Backup is damaged: '.basename($latest));

            return self::FAILURE;
        }
        $age = (time() - filemtime($latest)) / 3600;
        if ($age > 26) {
            $this->error(sprintf('Newest backup is %.0f hours old: %s', $age, basename($latest)));

            return self::FAILURE;
        }
        $this->info('OK '.basename($latest).sprintf(' (%.1f h old)', $age));

        return self::SUCCESS;
    }
}
