<?php

use App\Addons\Backup\Services\BackupService;
use Illuminate\Support\Facades\File;

// Writes a fixed dump: the real one commits the transaction that isolates each test.
class StubbedDumpBackupService extends BackupService
{
    public const DUMP = '-- dump of the test database';

    protected function dumpDatabase(string $targetPath): void
    {
        File::put($targetPath, self::DUMP);
    }
}
