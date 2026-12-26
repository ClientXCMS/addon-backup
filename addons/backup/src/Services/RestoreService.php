<?php

namespace App\Addons\Backup\Services;

use App\Addons\Backup\Backup\DumpImporter;
use App\Addons\Backup\Exceptions\BackupException;
use App\Addons\Backup\Models\BackupLog;
use App\Addons\Backup\Support\ZipHelper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

class RestoreService
{
    public function __construct(
        protected BackupService $backupService
    ) {}

    /** @return ?list<string> the tables created after the backup and left in place, null when the archive does not tell them */
    public function restoreDatabaseFromBackup(string $identifier, bool $dropNewerTables = false): ?array
    {
        return $this->withExtractedBackup($identifier, function (string $path) use ($dropNewerTables) {
            $sqlFile = $path . '/database.sql';
            if (! File::exists($sqlFile)) {
                throw BackupException::missingArtifact('database.sql');
            }

            return $this->importDatabase($sqlFile, $dropNewerTables);
        });
    }

    public function restoreStorageFromBackup(string $identifier): void
    {
        $this->withExtractedBackup($identifier, function (string $path) {
            $archive = $path . '/storage.zip';
            if (! File::exists($archive)) {
                throw BackupException::missingArtifact('storage.zip');
            }

            $temp = $path . '/storage_extract';
            ZipHelper::extractZip($archive, $temp);

            $target = storage_path('app');
            File::deleteDirectory($target);
            File::ensureDirectoryExists($target);
            File::copyDirectory($temp, $target);
        });
    }

    /** @return ?list<string> as restoreDatabaseFromBackup() */
    public function restoreAllFromBackup(string $identifier, bool $dropNewerTables = false): ?array
    {
        return $this->withExtractedBackup($identifier, function (string $path) use ($dropNewerTables) {
            $newer = [];
            if (File::exists($path . '/database.sql')) {
                $newer = $this->importDatabase($path . '/database.sql', $dropNewerTables);
            }
            if (File::exists($path . '/storage.zip')) {
                $temp = $path . '/storage_extract';
                ZipHelper::extractZip($path . '/storage.zip', $temp);
                $target = storage_path('app');
                File::deleteDirectory($target);
                File::ensureDirectoryExists($target);
                File::copyDirectory($temp, $target);
            }

            return $newer;
        });
    }

    protected function withExtractedBackup(string $identifier, callable $callback): mixed
    {
        $workingDir = storage_path('framework/backup/restore-' . Str::uuid());
        $zipPath = $workingDir . '.zip';
        File::ensureDirectoryExists($workingDir);
        File::ensureDirectoryExists(dirname($zipPath));

        try {
            // The log of the run that created the archive names its provider and holds its fingerprint.
            $log = BackupLog::recordsChecksums() ? BackupLog::where('identifier', $identifier)->whereNotNull('checksum')->latest('id')->first() : null;
            if ($log === null) {
                $this->refuse('no_recorded_checksum', $identifier);
            }
            $this->backupService->forProvider($log->provider)->getDestination()->downloadBackup($identifier, $zipPath);
            if (! hash_equals($log->checksum, hash_file('sha256', $zipPath))) {
                $this->refuse('checksum_mismatch', $identifier);
            }
            ZipHelper::extractZip($zipPath, $workingDir);

            return $callback($workingDir);
        } finally {
            File::delete($zipPath);
            File::deleteDirectory($workingDir);
        }
    }

    private function refuse(string $reason, string $identifier): never
    {
        Log::warning('Backup restore refused', [
            'reason' => $reason,
            'identifier' => $identifier,
            'admin_id' => auth('admin')->id(),
        ]);

        throw new BackupException(__('backup::lang.messages.restore_'.$reason));
    }

    /** @return ?list<string> */
    protected function importDatabase(string $filePath, bool $dropNewerTables = false): ?array
    {
        $connectionName = config('database.default');
        $connection = config("database.connections.$connectionName");
        $driver = $connection['driver'] ?? $connectionName;

        try {
            $newer = match ($driver) {
                'mysql', 'mariadb' => (new DumpImporter(DB::connection()))->import($filePath, $dropNewerTables),
                'pgsql' => $this->importPostgres($connection, $filePath),
                'sqlite' => $this->importSqlite($connection, $filePath),
                default => throw BackupException::unsupportedDriver($driver),
            };
        } finally {
            // What the application remembers of the database (settings, catalogue) is older than what the import wrote.
            Cache::flush();
        }
        if ($dropNewerTables && $newer) {
            Log::notice('Tables created after the backup dropped', ['tables' => $newer, 'admin_id' => auth('admin')->id()]);

            return [];
        }

        return $newer;
    }

    protected function importPostgres(array $connection, string $filePath): void
    {
        $command = [
            'psql',
            '--host=' . (string) ($connection['host'] ?? '127.0.0.1'),
            '--port=' . (string) ($connection['port'] ?? 5432),
            '--username=' . (string) $connection['username'],
            '--dbname=' . (string) $connection['database'],
        ];

        $handle = fopen($filePath, 'r');
        $process = new Process($command, null, empty($connection['password']) ? [] : ['PGPASSWORD' => $connection['password']]);
        $process->setInput($handle);
        $this->runProcess($process);
        fclose($handle);
    }

    protected function importSqlite(array $connection, string $filePath): void
    {
        $database = $connection['database'];
        if (! str_starts_with($database, '/')) {
            $database = database_path($database);
        }

        File::copy($filePath, $database);
    }

    protected function runProcess(Process $process): void
    {
        try {
            $process->setTimeout(null);
            $process->mustRun();
        } catch (ProcessFailedException $exception) {
            throw new BackupException($exception->getMessage());
        }
    }
}
