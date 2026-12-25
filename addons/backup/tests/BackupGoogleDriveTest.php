<?php

use App\Addons\Backup\Models\BackupLog;
use App\Addons\Backup\Models\BackupProvider;
use App\Addons\Backup\Services\BackupService;
use App\Models\Admin\Admin;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once __DIR__.'/Fixtures/LoadsBackupAddon.php';

/** Backups are kept in Google Drive like on any other storage, and its settings are tried when they are saved. */
class BackupGoogleDriveTest extends TestCase
{
    use LoadsBackupAddon;

    public static function folders(): array
    {
        return ['a chosen folder' => ['chosen'], 'the folder of the addon' => [null]];
    }

    #[DataProvider('folders')]
    public function test_an_archive_is_sent_listed_downloaded_restored_and_deleted(?string $folder): void
    {
        $this->drive->folder('chosen');
        $member = $this->member();
        $provider = $this->google($folder);

        $this->backUp($member, $provider)->assertSessionHas('success');
        $this->backUp($member, $provider)->assertSessionHas('success');

        [$first, $second] = BackupLog::orderBy('id')->get()->all();
        $kept = $folder ?? collect($this->drive->files)->where('name', 'backups')->sole()['id'];
        $files = $this->drive->contents($kept);
        $this->assertEqualsCanonicalizing([$first->identifier.'.zip', $first->identifier.'.json', $second->identifier.'.zip', $second->identifier.'.json'], array_keys($files));
        $this->assertSame($first->checksum, hash('sha256', $files[$first->identifier.'.zip']));

        $listed = $this->be($member, 'admin')->get(route('admin.backups.index'))->assertOk()->viewData('backups');
        $this->assertEqualsCanonicalizing([$first->identifier, $second->identifier], $listed->pluck('identifier')->all());
        $this->assertSame(strlen($files[$first->identifier.'.zip']), $listed->firstWhere('identifier', $first->identifier)->size);

        $download = $this->get(route('admin.backups.download', $first->identifier))->assertOk();
        $this->assertSame($files[$first->identifier.'.zip'], file_get_contents($download->baseResponse->getFile()->getPathname()));

        $this->restore($member, $first->identifier)->assertSessionHas('success', __('backup::lang.messages.restore_db_success'));
        $this->assertSame([StubbedDumpBackupService::DUMP], $this->restorer->imported);

        $this->delete(route('admin.backups.destroy', $first->identifier))->assertSessionHas('success', __('backup::lang.messages.delete_success'));
        $this->assertEqualsCanonicalizing([$second->identifier.'.zip', $second->identifier.'.json'], array_keys($this->drive->contents($kept)));
    }

    public function test_an_archive_is_sent_again_from_the_last_byte_google_kept(): void
    {
        $this->drive->folder('chosen');
        $this->drive->keptByRequest = 100;

        $this->backUp($this->member(), $this->google('chosen'))->assertSessionHas('success');

        $log = BackupLog::sole();
        $this->assertSame($log->checksum, hash('sha256', $this->drive->contents('chosen')[$log->identifier.'.zip']));
    }

    public function test_the_archives_older_than_the_retention_are_deleted_and_the_other_files_of_the_folder_are_kept(): void
    {
        $this->drive->folder('chosen');
        $descriptor = json_encode(['uuid' => 'expired', 'created_at' => now()->subDays(8)->toIso8601String()]);
        $this->drive->file('chosen', 'expired.zip', 'archive');
        $this->drive->file('chosen', 'expired.json', $descriptor);
        $this->drive->file('chosen', 'notes.json', $descriptor);
        $this->drive->file('chosen', 'holidays.zip', 'photographs');

        $this->backUp($this->member(), $this->google('chosen'))->assertSessionHas('success');

        $identifier = BackupLog::sole()->identifier;
        $this->assertEqualsCanonicalizing(['notes.json', 'holidays.zip', $identifier.'.zip', $identifier.'.json'], array_keys($this->drive->contents('chosen')));
        $this->assertCount(2, preg_grep('#^GET .*/drive/v3/files/#', $this->drive->requests));
    }

    public static function savedNames(): array
    {
        return ['the name of the folder' => [['base_path' => "l'archive\\2026"]], 'the identifier of the folder' => [['folder' => "l'archive\\2026"]]];
    }

    #[DataProvider('savedNames')]
    public function test_a_folder_saved_with_a_quote_is_found_again(array $settings): void
    {
        $this->drive->folder("l'archive\\2026");
        $provider = $this->google(null);
        $provider->update(['configuration' => $settings + $provider->configuration]);

        $this->backUp($this->member(), $provider)->assertSessionHas('success');
        $folders = count(array_filter($this->drive->files, fn (array $file) => ! isset($file['content'])));
        $this->backUp($this->member(), $provider)->assertSessionHas('success');

        $this->assertCount($folders, array_filter($this->drive->files, fn (array $file) => ! isset($file['content'])));
        $service = app(BackupService::class)->forProvider($provider);
        $this->assertCount(2, $service->getDestination()->listBackups());
    }

    public function test_a_destination_already_listed_lists_the_archive_it_stores_next(): void
    {
        $this->drive->folder('chosen');
        $service = app(BackupService::class)->forProvider($this->google('chosen'));
        $this->assertSame([], $service->getDestination()->listBackups());

        $result = $service->runBackup(true, false, 7, true);

        $this->assertSame([$result->identifier], array_column($service->getDestination()->listBackups(), 'identifier'));
    }

    public static function reasons(): array
    {
        return ['a reason' => ['storageQuotaExceeded', 'storageQuotaExceeded'], 'something else than a reason' => ['<b>reason</b>', '403']];
    }

    #[DataProvider('reasons')]
    public function test_a_backup_google_refuses_is_a_failure_that_names_its_reason(string $given, string $shown): void
    {
        $this->drive->folder('chosen');
        $this->drive->refused = ['PUT' => $given];
        $message = __('backup::providers.google.failed', ['reason' => $shown]);

        $this->backUp($this->member(), $this->google('chosen'))->assertSessionMissing('success')->assertSessionHas('error', $message);

        $log = BackupLog::sole();
        $this->assertSame(['failed', $message], [$log->status, $log->error_message]);
        $this->assertSame([], $this->drive->contents('chosen'));
        $this->assertSame([], File::allFiles(storage_path('framework/backup')));
    }

    public static function wrongSettings(): array
    {
        $capabilities = ['canAddChildren' => true, 'canDeleteChildren' => true];

        return [
            'a credential Google refuses' => [['refresh_token' => 'revoked'], 'refused', fn () => null],
            'a folder that does not exist' => [['folder' => 'unknown'], 'folder', fn () => null],
            'a file in place of the folder' => [['folder' => 'file-1'], 'folder', fn (FakeGoogleDrive $drive) => $drive->file('chosen', 'notes', 'text')],
            'a folder in the bin' => [[], 'folder', fn (FakeGoogleDrive $drive) => $drive->files['chosen']['trashed'] = true],
            'a folder that is read only' => [[], 'folder', fn (FakeGoogleDrive $drive) => $drive->folder('chosen', ['canAddChildren' => false] + $capabilities)],
            'a folder where nothing can be deleted' => [[], 'folder', fn (FakeGoogleDrive $drive) => $drive->folder('chosen', ['canDeleteChildren' => false] + $capabilities)],
            'a server without an access to Google' => [[], 'unreachable', fn (FakeGoogleDrive $drive) => $drive->isReachable = false],
            'a wrong credential without a folder' => [['refresh_token' => 'revoked', 'folder' => ''], 'refused', fn () => null],
        ];
    }

    #[DataProvider('wrongSettings')]
    public function test_a_provider_that_cannot_keep_backups_is_refused_with_the_reason(array $settings, string $message, callable $arrange): void
    {
        $this->drive->folder('chosen');
        $arrange($this->drive);
        $form = $this->form($settings + ['folder' => 'chosen'] + FakeGoogleDrive::CREDENTIALS);

        $this->be($this->member(), 'admin')->post(route('admin.backups.providers.store'), $form)
            ->assertSessionHasErrors(['configuration' => __('backup::providers.google.'.$message)]);

        $this->assertSame(0, BackupProvider::count());
        foreach (['client_id', 'client_secret', 'refresh_token'] as $field) {
            $this->assertNull(session()->getOldInput('configuration.'.$field));
        }
        foreach ($this->logged as $entry) {
            $this->assertStringNotContainsString('saved-', $entry['message'].($entry['exception'] ?? ''));
        }
    }

    public function test_the_settings_google_needs_are_required_and_the_folder_is_an_identifier(): void
    {
        $this->be($this->member(), 'admin');

        foreach (['client_id', 'client_secret', 'refresh_token'] as $field) {
            $this->post(route('admin.backups.providers.store'), $this->form([$field => ''] + FakeGoogleDrive::CREDENTIALS))
                ->assertSessionHasErrors(['configuration.'.$field => __('validation.required', ['attribute' => App\Addons\Backup\Support\ProviderConfiguration::label($field)])]);
        }
        $this->post(route('admin.backups.providers.store'), $this->form(['folder' => "x' or name contains 'y"] + FakeGoogleDrive::CREDENTIALS))->assertSessionHasErrors('configuration.folder');

        $this->assertSame(0, BackupProvider::count());
        $this->assertSame([], $this->drive->requests);
    }

    public function test_a_provider_is_saved_once_google_accepts_it_and_can_be_disabled_when_google_does_not_answer(): void
    {
        $this->be($this->member(), 'admin');
        $this->drive->folder('chosen');

        $this->post(route('admin.backups.providers.store'), $this->form(['folder' => 'chosen'] + FakeGoogleDrive::CREDENTIALS))->assertSessionHasNoErrors();
        $provider = BackupProvider::sole();
        $this->assertSame(['chosen'], array_keys($this->drive->files));

        $this->drive->isReachable = false;
        $this->put(route('admin.backups.providers.update', $provider), array_diff_key($this->form(['folder' => 'chosen']), ['enabled' => 0]))->assertSessionHasNoErrors();
        $this->assertFalse($provider->fresh()->enabled);
        $this->assertSame('saved-refresh-token', $provider->fresh()->configuration['refresh_token']);
    }

    public function test_the_texts_exist_in_french_and_in_english(): void
    {
        foreach (['folder_help', 'refused', 'folder', 'unreachable', 'failed'] as $key) {
            foreach (['fr', 'en'] as $locale) {
                $this->assertTrue(trans()->hasForLocale('backup::providers.google.'.$key, $locale), $key.' in '.$locale);
            }
        }
        $this->be($this->member(), 'admin')->get(route('admin.backups.providers.create'))->assertOk()->assertSee(__('backup::providers.google.folder_help'));
    }

    private function google(?string $folder): BackupProvider
    {
        $provider = $this->provider('Offsite');
        $provider->update(['driver' => 'google', 'configuration' => FakeGoogleDrive::CREDENTIALS + array_filter(['folder' => $folder])]);

        return $provider;
    }

    private function backUp(Admin $member, BackupProvider $provider): TestResponse
    {
        return $this->be($member, 'admin')->post(route('admin.backups.run'), ['provider_id' => $provider->id, 'include_database' => 'on']);
    }

    private function form(array $configuration): array
    {
        return ['name' => 'Drive', 'driver' => 'google', 'configuration' => $configuration, 'enabled' => 'on', 'frequency_hours' => 24, 'retention_days' => 7];
    }
}
