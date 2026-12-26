<?php

namespace App\Addons\Backup\Destinations;

use App\Addons\Backup\Contracts\BackupDestination;
use App\Addons\Backup\DTO\BackupDescriptor;
use App\Addons\Backup\DTO\StoredBackup;
use App\Addons\Backup\Exceptions\BackupException;
use App\Addons\Backup\Support\ZipHelper;
use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

abstract class AbstractBackupDestination implements BackupDestination
{
    public function __construct(
        protected string $disk,
        protected string $providerName,
        protected string $basePath = 'backups'
    ) {}

    /** @param  resource|string  $contents */
    abstract protected function write(string $path, $contents): void;

    /** @return list<string> */
    abstract protected function descriptors(): array;

    abstract protected function exists(string $path): bool;

    abstract protected function size(string $path): int;

    abstract protected function read(string $path): string;

    /** @return resource|null */
    abstract protected function stream(string $path);

    abstract protected function remove(string $path): void;

    public function store(string $pathToBackupDirectory): StoredBackup
    {
        $metadataPath = $pathToBackupDirectory . '/backup.json';
        if (! File::exists($metadataPath)) {
            throw new BackupException('Backup metadata file [backup.json] is missing.');
        }

        $metadata = json_decode(File::get($metadataPath), true) ?? [];
        $identifier = $metadata['uuid'] ?? (string) Str::uuid();
        $metadata['uuid'] = $identifier;
        $metadata['provider'] = $this->providerName;
        $metadata['disk'] = $this->disk;
        $metadata['filename'] = $metadata['filename'] ?? $this->buildFilename($identifier);

        $archivePath = $pathToBackupDirectory . '.zip';
        try {
            ZipHelper::zipDirectory($pathToBackupDirectory, $archivePath);
            $checksum = hash_file('sha256', $archivePath);
            $stream = fopen($archivePath, 'r');
            $this->write($this->zipPath($identifier), $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
            $this->write($this->metadataPath($identifier), json_encode($metadata, JSON_PRETTY_PRINT));
        } finally {
            File::delete($archivePath);
        }

        return new StoredBackup($identifier, $checksum);
    }

    public function listBackups(): array
    {
        $backups = [];
        foreach ($this->descriptors() as $file) {
            $payload = json_decode($this->read($file), true);
            if (! is_array($payload)) {
                continue;
            }
            $identifier = $payload['uuid'] ?? pathinfo($file, PATHINFO_FILENAME);
            if (! $this->exists($this->zipPath($identifier))) {
                continue;
            }
            $createdAt = isset($payload['created_at']) ? Carbon::parse($payload['created_at']) : now();
            $size = $this->size($this->zipPath($identifier));
            $backups[] = new BackupDescriptor(
                $identifier,
                $payload['filename'] ?? $this->buildFilename($identifier),
                $createdAt,
                $payload['type'] ?? 'full',
                $size,
                $payload['provider'] ?? $this->providerName,
                $payload['disk'] ?? $this->disk,
                $payload
            );
        }

        usort($backups, fn(BackupDescriptor $a, BackupDescriptor $b) => $b->createdAt <=> $a->createdAt);

        return $backups;
    }

    public function getBackup(string $identifier): ?BackupDescriptor
    {
        return collect($this->listBackups())->firstWhere('identifier', $identifier);
    }

    public function deleteBackup(string $identifier): void
    {
        $this->remove($this->zipPath($identifier));
        $this->remove($this->metadataPath($identifier));
    }

    public function downloadBackup(string $identifier, string $localTargetPath): void
    {
        if (! $this->exists($this->zipPath($identifier))) {
            throw new BackupException('Backup archive not found for identifier ' . $identifier);
        }

        File::ensureDirectoryExists(dirname($localTargetPath));
        $stream = $this->stream($this->zipPath($identifier));
        if (! $stream) {
            throw new BackupException('Unable to read remote backup stream.');
        }

        $local = fopen($localTargetPath, 'w+b');
        stream_copy_to_stream($stream, $local);
        fclose($stream);
        fclose($local);
    }

    protected function zipPath(string $identifier): string
    {
        return $this->basePath . '/' . $this->buildIdentifier($identifier) . '.zip';
    }

    protected function metadataPath(string $identifier): string
    {
        return $this->basePath . '/' . $this->buildIdentifier($identifier) . '.json';
    }

    protected function buildFilename(string $identifier): string
    {
        return 'backup-' . $identifier . '.zip';
    }

    protected function buildIdentifier(string $identifier): string
    {
        return trim($identifier);
    }
}
