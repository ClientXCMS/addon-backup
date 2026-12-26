<?php

namespace App\Addons\Backup\Destinations;

use App\Addons\Backup\Exceptions\BackupException;
use Exception;
use Google\Client;
use Google\Http\MediaFileUpload;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Google\Service\Exception as DriveException;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Utils;

/** Google Drive names its files by an identifier: the archives are in one folder, found there by their name. */
class GoogleDriveBackupDestination extends AbstractBackupDestination
{
    private const FOLDER = 'application/vnd.google-apps.folder';

    // Google asks for a multiple of 256 KiB.
    private const CHUNK = 8 * 1024 * 1024;

    private const SHARED = ['supportsAllDrives' => true];

    private ?Drive $drive = null;

    private ?string $folder;

    /** @var array<string, DriveFile>|null */
    private ?array $files = null;

    public function __construct(string $disk, string $basePath = 'backups')
    {
        parent::__construct($disk, 'google', $basePath);
        $this->folder = config('filesystems.disks.'.$disk.'.folder');
    }

    /** @throws BackupException when the account does not answer, or cannot keep backups in the folder */
    public function check(): void
    {
        if ($this->folder === null) {
            $this->folder();

            return;
        }

        $folder = $this->ask(fn (Drive $drive) => $drive->files->get($this->folder, ['fields' => 'trashed,capabilities(canAddChildren,canDeleteChildren)'] + self::SHARED));
        $capabilities = $folder->getCapabilities();
        // A file never accepts children. Google tells whether files can be deleted for a folder of a shared drive only.
        if ($folder->getTrashed() || ! $capabilities?->getCanAddChildren() || $capabilities->getCanDeleteChildren() === false) {
            throw new BackupException(__('backup::providers.google.folder'));
        }
    }

    protected function write(string $path, $contents): void
    {
        $folder = $this->folder() ?? $this->createFolder();
        $contents = Utils::streamFor($contents);

        $sent = $this->ask(function (Drive $drive) use ($path, $contents, $folder) {
            $client = $drive->getClient();
            $client->setDefer(true);
            try {
                $request = $drive->files->create(new DriveFile(['name' => basename($path), 'parents' => [$folder]]), ['fields' => 'id'] + self::SHARED);
                $upload = new MediaFileUpload($client, $request, 'application/octet-stream', '', true, self::CHUNK);
                $upload->setFileSize($contents->getSize());
                do {
                    $contents->seek($upload->getProgress());
                    $chunk = Utils::copyToString($contents, self::CHUNK);
                    $sent = $chunk === '' ? null : $upload->nextChunk($chunk);
                } while ($sent === false);

                return $sent;
            } finally {
                $client->setDefer(false);
            }
        });
        $this->files = null;

        if (! $sent instanceof DriveFile) {
            throw new BackupException(__('backup::lang.messages.store_failed'));
        }
    }

    protected function descriptors(): array
    {
        // The folder may hold other files: only those that come with an archive are read.
        $names = array_map(strval(...), array_keys($this->files()));

        return array_values(array_filter($names, fn (string $name) => str_ends_with($name, '.json') && $this->exists(substr($name, 0, -5).'.zip')));
    }

    protected function exists(string $path): bool
    {
        return isset($this->files()[basename($path)]);
    }

    protected function size(string $path): int
    {
        return (int) $this->files()[basename($path)]->getSize();
    }

    protected function read(string $path): string
    {
        return stream_get_contents($this->stream($path));
    }

    protected function stream(string $path)
    {
        $id = $this->files()[basename($path)]->getId();
        $stream = $this->ask(fn (Drive $drive) => $drive->files->get($id, ['alt' => 'media'] + self::SHARED))->getBody()->detach();
        rewind($stream);

        return $stream;
    }

    protected function remove(string $path): void
    {
        if ($this->exists($path)) {
            $this->ask(fn (Drive $drive) => $drive->files->delete($this->files()[basename($path)]->getId(), self::SHARED));
            unset($this->files[basename($path)]);
        }
    }

    /** @return array<string, DriveFile> */
    private function files(): array
    {
        if ($this->files === null) {
            $folder = $this->folder();
            $this->files = $folder === null ? [] : $this->find(self::quoted($folder).' in parents');
        }

        return $this->files;
    }

    private function folder(): ?string
    {
        return $this->folder ??= collect($this->find("'root' in parents and name = ".self::quoted($this->basePath)." and mimeType = '".self::FOLDER."'"))->first()?->getId();
    }

    private static function quoted(string $value): string
    {
        return "'".addcslashes($value, "\\'")."'";
    }

    private function createFolder(): string
    {
        return $this->folder = $this->ask(fn (Drive $drive) => $drive->files->create(new DriveFile(['name' => $this->basePath, 'mimeType' => self::FOLDER]), ['fields' => 'id']))->getId();
    }

    /** @return array<string, DriveFile> */
    private function find(string $query): array
    {
        $found = [];
        $page = null;
        do {
            $list = $this->ask(fn (Drive $drive) => $drive->files->listFiles(array_filter([
                'q' => $query.' and trashed = false',
                'fields' => 'nextPageToken,files(id,name,size)',
                'pageSize' => 1000,
                'pageToken' => $page,
                'includeItemsFromAllDrives' => true,
            ]) + self::SHARED));
            foreach ($list->getFiles() as $file) {
                $found[$file->getName()] = $file;
            }
        } while ($page = $list->getNextPageToken());

        return $found;
    }

    private function ask(callable $request): mixed
    {
        try {
            return $request($this->drive ??= $this->connect());
        } catch (BackupException $exception) {
            throw $exception;
        } catch (Exception $exception) {
            throw new BackupException(match (true) {
                $exception instanceof ConnectException => __('backup::providers.google.unreachable'),
                $exception->getCode() === 404 => __('backup::providers.google.folder'),
                default => __('backup::providers.google.failed', ['reason' => self::reason($exception)]),
            }, previous: $exception);
        }
    }

    private function connect(): Drive
    {
        $settings = config('filesystems.disks.'.$this->disk);
        $client = app(Client::class, ['config' => ['client_id' => $settings['client_id'] ?? '', 'client_secret' => $settings['client_secret'] ?? '', 'retry' => ['retries' => 3]]]);
        $client->setHttpClient(new HttpClient(['connect_timeout' => 10] + $client->getHttpClient()->getConfig()));
        // Kept by the client, which renews its access during a long transfer.
        $client->setAccessToken(['access_token' => '', 'refresh_token' => $settings['refresh_token'] ?? '']);
        if (! isset($client->fetchAccessTokenWithRefreshToken()['access_token'])) {
            throw new BackupException(__('backup::providers.google.refused'));
        }

        return new Drive($client);
    }

    // Shown on a page: the code Google gives, without the text that comes with it.
    private static function reason(Exception $exception): string
    {
        $reason = $exception instanceof DriveException ? ($exception->getErrors()[0]['reason'] ?? null) : null;

        return is_string($reason) && ctype_alnum($reason) ? $reason : (string) (int) $exception->getCode();
    }
}
