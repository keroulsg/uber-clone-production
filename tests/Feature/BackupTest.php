<?php

namespace Tests\Feature;

use Tests\TestCase;

class BackupTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (glob(storage_path('app/backups/go-*')) ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    public function test_backup_writes_a_verifiable_dump_and_detects_damage(): void
    {
        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('sqlite path');
        }
        $this->artisan('backup:verify')->assertFailed(); // nothing yet
        $this->artisan('backup:run --verify')->assertSuccessful();
        $this->artisan('backup:verify')->assertSuccessful();

        $file = (glob(storage_path('app/backups/go-*.sql.gz')) ?: [])[0];
        file_put_contents($file, 'damaged');
        $this->artisan('backup:verify')->assertFailed();
    }
}
