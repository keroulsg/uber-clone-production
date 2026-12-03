<?php

return [
    // Local folder (inside storage/app) for dumps. Copy them off the server too: set BACKUP_DISK to an S3-compatible disk.
    'path' => 'backups',
    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),
    'disk' => env('BACKUP_DISK'), // optional second copy, a disk name from config/filesystems.php
    'pg_dump' => env('PG_DUMP_BINARY', 'pg_dump'),
    'at' => env('BACKUP_AT', '03:00'),
];
