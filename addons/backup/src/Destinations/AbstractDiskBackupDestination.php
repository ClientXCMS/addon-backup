<?php

namespace App\Addons\Backup\Destinations;

use App\Addons\Backup\Exceptions\BackupException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

abstract class AbstractDiskBackupDestination extends AbstractBackupDestination
{
    private Filesystem $filesystem;

    public function __construct(string $disk, string $providerName, string $basePath = 'backups')
    {
        parent::__construct($disk, $providerName, $basePath);
        // Built now, from the configuration of this provider: the manager keeps a named disk for the whole process, whatever its configuration becomes.
        $this->filesystem = Storage::build(config('filesystems.disks.'.$disk));
    }

    protected function write(string $path, $contents): void
    {
        if (! $this->filesystem->put($path, $contents)) {
            throw new BackupException(__('backup::lang.messages.store_failed'));
        }
    }

    protected function descriptors(): array
    {
        return array_values(array_filter($this->filesystem->files($this->basePath), fn (string $file) => str_ends_with($file, '.json')));
    }

    protected function exists(string $path): bool
    {
        return $this->filesystem->exists($path);
    }

    protected function size(string $path): int
    {
        return (int) $this->filesystem->size($path);
    }

    protected function read(string $path): string
    {
        return (string) $this->filesystem->get($path);
    }

    protected function stream(string $path)
    {
        return $this->filesystem->readStream($path);
    }

    protected function remove(string $path): void
    {
        $this->filesystem->delete($path);
    }
}
