<?php

use App\Addons\Backup\BackupServiceProvider;
use App\Addons\Backup\Models\BackupLog;
use App\Addons\Backup\Models\BackupProvider;
use App\Addons\Backup\Services\BackupService;
use App\Addons\Backup\Services\RestoreService;
use App\Extensions\ExtensionManager;
use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait LoadsBackupAddon
{
    use RefreshDatabase;

    private const PERMISSION = 'admin.manage_backups';

    private string $sandbox;

    private RecordingRestoreService $restorer;

    private FakeGoogleDrive $drive;

    /** @var list<array<string, mixed>> */
    private array $logged = [];

    // A restoration replaces storage/app and imports a dump: each test gets a storage folder of its own, and no database is read or rewritten.
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $this->sandbox = sys_get_temp_dir().'/backup-addon-test-'.bin2hex(random_bytes(6));
        mkdir($this->sandbox.'/storage/app', 0775, true);
        touch($this->sandbox.'/storage/installed');
        $app->useStoragePath($this->sandbox.'/storage');
        ExtensionManager::writeExtensionJson([
            'addons' => [[
                'uuid' => 'backup',
                'version' => '1.0',
                'type' => 'addon',
                'installed' => true,
                'enabled' => true,
                'api' => ['providers' => [['provider' => BackupServiceProvider::class]]],
            ]],
        ]);
        $app['extension']->autoload($app);
        // The addon is registered after the boot here, when the names of its routes are no longer indexed.
        $app['router']->getRoutes()->refreshNameLookups();

        return $app;
    }

    // An earlier class of the same run may have refreshed the database without the tables of the addon: migrate again.
    protected function beforeRefreshingDatabase(): void
    {
        RefreshDatabaseState::$migrated = RefreshDatabaseState::$migrated && Schema::hasTable('backup_logs');
    }

    protected function setUpLoadsBackupAddon(): void
    {
        $this->assertArrayHasKey(BackupServiceProvider::class, app()->getLoadedProviders());
        $this->assertTrue(Schema::hasTable('backup_logs'));
        $this->assertStringStartsWith($this->sandbox, storage_path('app'));
        // Declared here: the classes of the addon are known once the application has loaded it.
        require_once __DIR__.'/RecordingRestoreService.php';
        require_once __DIR__.'/StubbedDumpBackupService.php';
        require_once __DIR__.'/FakeGoogleDrive.php';
        $this->drive = FakeGoogleDrive::install();
        $this->app->bind(BackupService::class, StubbedDumpBackupService::class);
        $this->restorer = new RecordingRestoreService(new BackupService);
        $this->app->instance(RestoreService::class, $this->restorer);
        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->logged[] = ['message' => $event->message, 'level' => $event->level] + $event->context;
        });
    }

    protected function tearDownLoadsBackupAddon(): void
    {
        File::deleteDirectory($this->sandbox);
    }

    private function member(array $permissions = [self::PERMISSION]): Admin
    {
        $member = $this->createAdminWithPermissions($permissions);
        $this->assertSame(count($permissions), Permission::whereIn('name', $permissions)->count());
        $this->assertSame($permissions, $member->role->permissions()->pluck('name')->all());
        $this->assertFalse((bool) $member->role->is_admin);

        return $member;
    }

    private function provider(string $name = 'Primary', array $configuration = []): BackupProvider
    {
        return BackupProvider::create([
            'name' => $name,
            'driver' => 'local',
            'configuration' => $configuration + ['root' => $this->sandbox.'/'.Str::slug($name), 'base_path' => 'backups'],
            'enabled' => true,
            'frequency_hours' => 24,
            'retention_days' => 7,
        ]);
    }

    private function archivePath(BackupProvider $provider, string $identifier, string $extension = 'zip'): string
    {
        return $provider->configuration['root'].'/backups/'.$identifier.'.'.$extension;
    }

    // In production each request and each command starts without a disk already resolved for another provider.
    private function freshDisk(): void
    {
        Storage::forgetDisk('backups');
    }

    // An update of the addon from the extensions page runs no migration: the tables are then those of the earlier version.
    private function withoutTheFingerprintColumn(): void
    {
        $this->beforeApplicationDestroyed(fn () => RefreshDatabaseState::$migrated = false);
        if (Schema::hasColumn('backup_logs', 'checksum')) {
            Schema::table('backup_logs', fn (Blueprint $table) => $table->dropColumn('checksum'));
        }
    }

    private function backUpFromThePage(Admin $member, BackupProvider $provider, array $sections = ['include_database' => 'on']): string
    {
        $this->freshDisk();
        $this->be($member, 'admin')->post(route('admin.backups.run'), ['provider_id' => $provider->id] + $sections)->assertSessionHas('success');
        $identifier = BackupLog::where('provider_id', $provider->id)->where('status', 'success')->latest('id')->value('identifier');
        $this->assertFileExists($this->archivePath($provider, $identifier));

        return $identifier;
    }

    // The scheduled run makes its own service, so it really dumps the database, which commits the transaction that isolates the test: the database is migrated again afterwards.
    private function runScheduledBackup(): void
    {
        $this->beforeApplicationDestroyed(fn () => RefreshDatabaseState::$migrated = false);
        $this->freshDisk();
        $this->artisan('backup:run', ['--force' => true])->assertSuccessful();
    }

    // An archive written straight to the storage of a provider, with the descriptor the list reads.
    private function dropArchive(BackupProvider $provider, string $identifier, string $dump, string $type = 'full'): void
    {
        $files = $this->sandbox.'/dropped-storage.zip';
        $zip = new ZipArchive;
        $zip->open($files, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('dropped.txt', $dump);
        $zip->close();

        File::ensureDirectoryExists(dirname($this->archivePath($provider, $identifier)));
        $zip->open($this->archivePath($provider, $identifier), ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('database.sql', $dump);
        $zip->addFile($files, 'storage.zip');
        $zip->close();
        File::put($this->archivePath($provider, $identifier, 'json'), json_encode([
            'uuid' => $identifier,
            'type' => $type,
            'created_at' => '2026-01-15T08:00:00+00:00',
            'filename' => 'backup-'.$identifier.'.zip',
        ]));
    }

    private function restore(Admin $member, string $identifier, string $section = 'db'): TestResponse
    {
        $this->freshDisk();

        return $this->be($member, 'admin')->from(route('admin.backups.index'))->post(route('admin.backups.restore.'.$section, $identifier));
    }

    /** @return list<array<string, mixed>> */
    private function logged(string $message): array
    {
        return array_values(array_map(
            fn (array $entry) => Arr::except($entry, 'message'),
            array_filter($this->logged, fn (array $entry) => $entry['message'] === $message)
        ));
    }
}
