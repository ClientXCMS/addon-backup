<?php

use App\Addons\Backup\Models\BackupLog;
use App\Addons\Backup\Models\BackupProvider;
use App\Addons\Backup\Services\BackupService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once __DIR__.'/Fixtures/LoadsBackupAddon.php';

class BackupSeveralProvidersTest extends TestCase
{
    use LoadsBackupAddon;

    private ?string $unreadable = null;

    public function test_two_scheduled_runs_store_the_archives_of_each_provider_on_its_own_storage(): void
    {
        $first = $this->provider('First');
        $second = $this->provider('Second');
        $first->update(['retention_days' => 0]);
        $this->dropArchive($first, 'kept-by-first', 'dump');
        $this->dropArchive($second, 'expired-on-second', 'dump');

        $this->runScheduledBackup();
        $this->artisan('backup:run', ['--force' => true])->assertSuccessful();

        foreach ([[$first, ['kept-by-first']], [$second, []]] as [$provider, $kept]) {
            $logs = BackupLog::where('provider_id', $provider->id)->orderBy('id')->get();
            $this->assertSame(['success', 'success'], $logs->pluck('status')->all());
            $this->assertEqualsCanonicalizing([...$logs->pluck('identifier')->all(), ...$kept], $this->stored($provider, 'zip'));
            $this->assertEqualsCanonicalizing([...$logs->pluck('identifier')->all(), ...$kept], $this->stored($provider, 'json'));
            foreach ($logs as $log) {
                $this->assertSame(hash_file('sha256', $this->archivePath($provider, $log->identifier)), $log->checksum);
            }
        }
    }

    public function test_the_page_lists_each_archive_under_its_provider_and_reaches_it_there(): void
    {
        $member = $this->member();
        $first = $this->provider('First');
        $second = $this->provider('Second');
        $ofFirst = $this->backUpFromThePage($member, $first);
        $ofSecond = $this->backUpFromThePage($member, $second);

        // From here on, one process answers every request, as a long-lived worker does.
        $this->assertEqualsCanonicalizing([[$ofFirst, 'First'], [$ofSecond, 'Second']], $this->listed($member));
        $this->assertSame([[$ofSecond, 'Second']], $this->listed($member, $second));
        $this->assertSame([[$ofFirst, 'First']], $this->listed($member, $first));

        $download = $this->be($member, 'admin')->get(route('admin.backups.download', $ofSecond))->assertOk();
        $this->assertFileEquals($this->archivePath($second, $ofSecond), $download->baseResponse->getFile()->getPathname());

        $this->be($member, 'admin')->post(route('admin.backups.restore.db', $ofSecond))->assertSessionHas('success', __('backup::lang.messages.restore_db_success'));
        $this->assertCount(1, $this->restorer->imported);

        $this->be($member, 'admin')->delete(route('admin.backups.destroy', $ofSecond))->assertSessionHas('success', __('backup::lang.messages.delete_success'));
        $this->assertSame([], $this->stored($second, 'zip'));
        $this->assertSame([], $this->stored($second, 'json'));
        $this->assertSame([$ofFirst], $this->stored($first, 'zip'));
        $this->assertSame([$ofFirst], BackupLog::pluck('identifier')->all());
    }

    public function test_an_archive_is_reached_on_the_storage_that_holds_it_when_the_journal_names_another_provider(): void
    {
        $member = $this->member();
        $first = $this->provider('First');
        $second = $this->provider('Second');
        $this->dropArchive($first, 'held-by-first', 'dump');
        BackupLog::create(['provider_id' => $second->id, 'identifier' => 'held-by-first', 'status' => 'success', 'started_at' => now()]);

        $this->assertSame([['held-by-first', 'First']], $this->listed($member, $first));
        $this->be($member, 'admin')->get(route('admin.backups.download', 'held-by-first'))->assertOk();
        $this->be($member, 'admin')->delete(route('admin.backups.destroy', 'held-by-first'))->assertSessionHas('success', __('backup::lang.messages.delete_success'));

        $this->assertSame([], $this->stored($first, 'zip'));
        $this->assertSame(0, BackupLog::count());
    }

    public static function failures(): array
    {
        return ['a provider that does not answer' => [true], 'a storage that cannot be read' => [false]];
    }

    #[DataProvider('failures')]
    public function test_an_archive_is_reached_while_another_provider_fails(bool $isRemote): void
    {
        $member = $this->member();
        $failing = $this->failing($isRemote);
        $second = $this->provider('Second');

        foreach ([false, true] as $isNamed) {
            $this->dropArchive($second, 'held-by-second', 'dump');
            if ($isNamed) {
                BackupLog::create(['provider_id' => $failing->id, 'identifier' => 'held-by-second', 'status' => 'success', 'started_at' => now()]);
            }
            $this->logged = [];

            $this->be($member, 'admin')->get(route('admin.backups.download', 'held-by-second'))->assertOk();
            $this->assertCount(1, $this->logged('Backup provider not searched'));
            $entry = $this->logged('Backup provider not searched')[0];
            $this->assertSame(['warning', $failing->id, 'held-by-second'], [$entry['level'], $entry['provider_id'], $entry['identifier']]);
            $this->assertNotEmpty($entry['error']);
            $this->assertStringNotContainsString('saved-', json_encode($entry));

            $this->delete(route('admin.backups.destroy', 'held-by-second'))->assertSessionHas('success', __('backup::lang.messages.delete_success'));
            $this->assertSame([], $this->stored($second, 'zip'));
        }
    }

    #[DataProvider('failures')]
    public function test_an_archive_that_is_not_found_while_a_provider_fails_is_not_said_missing(bool $isRemote): void
    {
        $this->failing($isRemote);
        $this->provider('Second');
        $this->be($this->member(), 'admin')->from(route('admin.backups.index'));

        $this->get(route('admin.backups.download', 'unknown'))->assertRedirect(route('admin.backups.index'))->assertSessionHas('error', __('backup::lang.messages.search_incomplete'));
        $this->from(route('admin.backups.index'))->delete(route('admin.backups.destroy', 'unknown'))->assertSessionHas('error', __('backup::lang.messages.search_incomplete'));

        foreach (['fr', 'en'] as $locale) {
            $this->assertTrue(trans()->hasForLocale('backup::lang.messages.search_incomplete', $locale));
        }
    }

    public function test_a_search_without_a_result_leaves_the_next_one_look_everywhere(): void
    {
        $this->dropArchive($this->provider('First'), 'held-by-first', 'dump');
        $this->provider('Second');
        $service = app(BackupService::class);

        $this->assertNull($service->getBackup('unknown'));
        $this->assertSame('held-by-first', $service->getBackup('held-by-first')?->identifier);
        $this->be($this->member(), 'admin')->get(route('admin.backups.download', 'unknown'))->assertNotFound();
    }

    public function test_an_archive_of_a_disabled_provider_is_reached_when_the_journal_names_it(): void
    {
        $disabled = $this->provider('Disabled');
        $disabled->update(['enabled' => false]);
        $this->dropArchive($disabled, 'held-by-disabled', 'dump');
        $service = app(BackupService::class);

        $this->assertNull($service->getBackup('held-by-disabled'));
        BackupLog::create(['provider_id' => $disabled->id, 'identifier' => 'held-by-disabled', 'status' => 'success', 'started_at' => now()]);
        $this->assertSame('held-by-disabled', $service->getBackup('held-by-disabled')?->identifier);
    }

    #[DataProvider('unreachable')]
    public function test_the_journal_names_a_failing_provider_without_its_credentials(string $driver, array $configuration, string $expected): void
    {
        // The S3 storage is a package the operator adds: its errors repeat the address and the answer of the server.
        Storage::extend('s3', function ($app, array $config) {
            $error = 'Error executing "ListObjectsV2" on "'.$config['endpoint'].'/backups"; <AWSAccessKeyId>'.$config['key'].'</AWSAccessKeyId>';
            throw new RuntimeException($error, 0, new RuntimeException($error));
        });
        $failing = $this->provider('Failing');
        $failing->update(['driver' => $driver, 'configuration' => $configuration]);
        $this->dropArchive($this->provider('Second'), 'held-by-second', 'dump');
        $this->be($this->member(), 'admin');

        $this->get(route('admin.backups.download', 'held-by-second'))->assertOk();
        $this->get(route('admin.backups.index'))->assertOk();

        $entry = $this->logged('Backup provider not searched')[0];
        $this->assertStringContainsString($expected, $entry['error']);
        $this->assertNotEmpty($entry['cause']);
        $listed = array_column(array_filter($this->logged, fn (array $entry) => str_starts_with($entry['message'], 'Could not list backups for provider Failing')), 'message');
        $this->assertCount(1, $listed);
        $this->assertStringContainsString($expected, $listed[0]);
        $this->assertStringNotContainsString('saved-', print_r($this->logged, true));
    }

    public static function unreachable(): array
    {
        $server = ['username' => 'saved-user', 'password' => 'saved-password', 'port' => 1, 'root' => '/', 'timeout' => 1];
        $bucket = ['key' => 'saved-key', 'secret' => 'saved-secret', 'region' => 'eu', 'bucket' => 'backups'];

        return [
            'a server' => ['sftp', $server + ['host' => 'saved-name:saved-p@ss/word@127.0.0.1'], 'Unable to connect to host: 127.0.0.1'],
            'a bucket' => ['s3', $bucket + ['endpoint' => 'https://saved-name:saved-word@s3.example.com/a@b'], '"https://s3.example.com/a@b/backups"; <AWSAccessKeyId>***<'],
        ];
    }

    private function failing(bool $isRemote): BackupProvider
    {
        $provider = $this->provider('Failing');
        if ($isRemote) {
            $this->drive->isReachable = false;
            $provider->update(['driver' => 'google', 'configuration' => FakeGoogleDrive::CREDENTIALS]);
        } else {
            File::ensureDirectoryExists($provider->configuration['root'].'/backups');
            chmod($provider->configuration['root'].'/backups', 0);
            $this->unreadable = $provider->configuration['root'].'/backups';
        }

        return $provider;
    }

    protected function tearDown(): void
    {
        if ($this->unreadable !== null) {
            chmod($this->unreadable, 0700);
        }
        parent::tearDown();
    }

    /** @return list<string> */
    private function stored(BackupProvider $provider, string $extension): array
    {
        return array_map(fn (string $path) => basename($path, '.'.$extension), glob($provider->configuration['root'].'/backups/*.'.$extension) ?: []);
    }

    /** @return list<array{string, string}> */
    private function listed($member, ?BackupProvider $provider = null): array
    {
        $backups = $this->be($member, 'admin')->get(route('admin.backups.index', $provider ? ['provider' => $provider->id] : []))->assertOk()->viewData('backups');

        return $backups->map(fn ($backup) => [$backup->identifier, $backup->provider_name])->all();
    }
}
