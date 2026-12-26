<?php

use App\Addons\Backup\Models\BackupLog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once __DIR__.'/Fixtures/LoadsBackupAddon.php';

class BackupRestoreTest extends TestCase
{
    use LoadsBackupAddon;

    private const REFUSAL = 'Backup restore refused';

    public function test_the_files_of_a_backup_made_from_the_page_are_restored(): void
    {
        $member = $this->member();
        $this->keep('before');
        $identifier = $this->backUpFromThePage($member, $this->provider(), ['include_storage' => 'on']);
        $this->keep('after');
        File::put(storage_path('app/added.txt'), 'added');

        $this->restore($member, $identifier, 'storage')->assertSessionHas('success', __('backup::lang.messages.restore_storage_success'));

        $this->assertSame('before', File::get(storage_path('app/kept.txt')));
        $this->assertFileDoesNotExist(storage_path('app/added.txt'));
        $this->assertSame([], $this->restorer->imported);
        $this->assertSame([], $this->logged(self::REFUSAL));
    }

    public function test_the_database_of_a_backup_made_from_the_page_is_restored(): void
    {
        $member = $this->member();
        $this->keep('current');
        $identifier = $this->backUpFromThePage($member, $this->provider());

        $this->restore($member, $identifier)->assertSessionHas('success', __('backup::lang.messages.restore_db_success'));

        $this->assertSame([StubbedDumpBackupService::DUMP], $this->restorer->imported);
        $this->assertSame('current', File::get(storage_path('app/kept.txt')));
    }

    public function test_a_backup_made_by_the_scheduled_command_is_restored_in_full(): void
    {
        $member = $this->member();
        $provider = $this->provider();
        $this->keep('before');
        $this->runScheduledBackup();
        $log = BackupLog::where('provider_id', $provider->id)->sole();
        $this->assertSame('success', $log->status);
        $this->assertTrue(Schema::hasColumn('backup_logs', 'checksum'));
        $this->assertSame(hash_file('sha256', $this->archivePath($provider, $log->identifier)), $log->checksum);
        $this->keep('after');

        $this->restore($member, $log->identifier, 'all')->assertSessionHas('success', __('backup::lang.messages.restore_all_success'));

        $this->assertSame('before', File::get(storage_path('app/kept.txt')));
        $this->assertCount(1, $this->restorer->imported);
    }

    public function test_a_backup_is_restored_from_the_provider_that_made_it(): void
    {
        $member = $this->member();
        $first = $this->provider('First');
        $second = $this->provider('Second');
        $identifier = $this->backUpFromThePage($member, $first);
        $this->dropArchive($second, $identifier, '-- kept by another provider');

        $this->restore($member, $identifier)->assertSessionHas('success');

        $this->assertSame([StubbedDumpBackupService::DUMP], $this->restorer->imported);

        File::delete($this->archivePath($first, $identifier));
        $this->restore($member, $identifier);
        $this->assertNotNull(session('error'));
        $this->assertCount(1, $this->restorer->imported);
    }

    public function test_the_backups_need_the_permission(): void
    {
        $provider = $this->provider();
        $identifier = $this->backUpFromThePage($this->member(), $provider);
        $this->be($this->member(['admin.manage_extensions']), 'admin');

        $this->get(route('admin.backups.index'))->assertForbidden();
        $this->post(route('admin.backups.run'), ['provider_id' => $provider->id])->assertForbidden();
        $this->get(route('admin.backups.download', $identifier))->assertForbidden();
        $this->post(route('admin.backups.restore.db', $identifier))->assertForbidden();
        $this->post(route('admin.backups.restore.storage', $identifier))->assertForbidden();
        $this->post(route('admin.backups.restore.all', $identifier))->assertForbidden();
        $this->delete(route('admin.backups.destroy', $identifier))->assertForbidden();

        $this->assertFileExists($this->archivePath($provider, $identifier));
        $this->assertSame(1, BackupLog::count());
        $this->assertSame([], $this->restorer->imported);
    }

    public function test_a_backup_made_from_the_page_records_the_fingerprint_of_its_archive(): void
    {
        $this->assertTrue(Schema::hasColumn('backup_logs', 'checksum'));
        $provider = $this->provider();

        $identifier = $this->backUpFromThePage($this->member(), $provider);

        $log = BackupLog::where('identifier', $identifier)->sole();
        $this->assertSame(hash_file('sha256', $this->archivePath($provider, $identifier)), $log->checksum);
        $this->assertSame(['success', 'database'], [$log->status, $log->type]);
        $this->assertNotNull($log->completed_at);
    }

    public function test_a_backup_ends_without_a_fingerprint_until_the_column_is_added(): void
    {
        $member = $this->member();
        $first = $this->provider('First');
        $second = $this->provider('Second');
        $this->withoutTheFingerprintColumn();

        $this->backUpFromThePage($member, $first);
        $this->freshDisk();
        $scheduled = rescue(fn () => Artisan::call('backup:run', ['--force' => true]), fn (Throwable $exception) => $exception->getMessage(), false);

        $this->assertSame(0, $scheduled);
        $this->assertSame(['success', 'success', 'success'], BackupLog::orderBy('id')->pluck('status')->all());
        $this->assertNotNull($first->fresh()->last_run_at);
        $this->assertNotNull($second->fresh()->last_run_at);
    }

    #[DataProvider('sections')]
    public function test_an_archive_this_installation_did_not_create_is_not_restored(string $section): void
    {
        $member = $this->member();
        $this->keep('current');
        $this->dropArchive($this->provider(), 'dropped-on-the-storage', '-- dropped on the storage');

        $response = $this->restore($member, 'dropped-on-the-storage', $section);

        $this->assertRefused($response, 'restore_no_recorded_checksum');
    }

    #[DataProvider('sections')]
    public function test_an_archive_made_before_fingerprints_were_recorded_is_not_restored(string $section): void
    {
        $member = $this->member();
        $identifier = $this->backUpFromThePage($member, $this->provider(), ['include_database' => 'on', 'include_storage' => 'on']);
        BackupLog::where('identifier', $identifier)->update(['checksum' => null]);
        $this->keep('current');

        $response = $this->restore($member, $identifier, $section);

        $this->assertRefused($response, 'restore_no_recorded_checksum');
    }

    #[DataProvider('sections')]
    public function test_an_archive_changed_on_the_storage_is_not_restored(string $section): void
    {
        $member = $this->member();
        $provider = $this->provider();
        $identifier = $this->backUpFromThePage($member, $provider, ['include_database' => 'on', 'include_storage' => 'on']);
        $this->dropArchive($provider, $identifier, '-- changed on the storage');
        $this->keep('current');

        $response = $this->restore($member, $identifier, $section);

        $this->assertRefused($response, 'restore_checksum_mismatch');
    }

    public static function sections(): array
    {
        return ['the database' => ['db'], 'the files' => ['storage'], 'both' => ['all']];
    }

    public function test_an_archive_replaced_by_another_backup_of_the_installation_is_not_restored(): void
    {
        $member = $this->member();
        $provider = $this->provider();
        $older = $this->backUpFromThePage($member, $provider);
        $recent = $this->backUpFromThePage($member, $provider);
        $this->assertNotSame(hash_file('sha256', $this->archivePath($provider, $older)), hash_file('sha256', $this->archivePath($provider, $recent)));
        File::copy($this->archivePath($provider, $older), $this->archivePath($provider, $recent));
        $this->keep('current');

        $this->assertRefused($this->restore($member, $recent), 'restore_checksum_mismatch');

        $this->restore($member, $older)->assertSessionHas('success');
        $this->assertCount(1, $this->restorer->imported);
    }

    public function test_an_archive_moved_with_its_provider_is_restored_and_another_one_in_its_place_is_not(): void
    {
        $member = $this->member();
        $provider = $this->provider();
        $identifier = $this->backUpFromThePage($member, $provider);
        $elsewhere = ['root' => $this->sandbox.'/moved', 'base_path' => 'backups'];
        File::moveDirectory($provider->configuration['root'], $elsewhere['root']);
        $provider->update(['configuration' => $elsewhere]);

        $this->restore($member, $identifier)->assertSessionHas('success');
        $this->assertCount(1, $this->restorer->imported);

        $this->dropArchive($provider->fresh(), $identifier, '-- another archive in its place');
        $this->keep('current');
        $this->restorer->imported = [];

        $this->assertRefused($this->restore($member, $identifier), 'restore_checksum_mismatch');
    }

    public function test_a_file_that_is_not_an_archive_is_compared_before_it_is_opened(): void
    {
        $member = $this->member();
        $provider = $this->provider();
        $identifier = $this->backUpFromThePage($member, $provider);
        File::put($this->archivePath($provider, $identifier), 'not an archive');
        $this->keep('current');

        $this->assertRefused($this->restore($member, $identifier), 'restore_checksum_mismatch');
    }

    public function test_nothing_is_restored_until_the_fingerprint_column_is_added(): void
    {
        $member = $this->member();
        $this->withoutTheFingerprintColumn();
        $identifier = $this->backUpFromThePage($member, $this->provider(), ['include_database' => 'on', 'include_storage' => 'on']);
        $this->keep('current');

        $this->assertRefused($this->restore($member, $identifier, 'all'), 'restore_no_recorded_checksum');
    }

    public function test_a_refused_restoration_is_logged_with_its_reason(): void
    {
        $member = $this->member();
        $provider = $this->provider();
        $identifier = $this->backUpFromThePage($member, $provider);
        $this->dropArchive($provider, $identifier, '-- changed on the storage');

        $this->restore($member, 'unknown-archive');
        $this->restore($member, $identifier, 'all');

        $refusal = fn (string $reason, string $archive) => ['level' => 'warning', 'reason' => $reason, 'identifier' => $archive, 'admin_id' => $member->id];
        $this->assertSame([
            $refusal('no_recorded_checksum', 'unknown-archive'),
            $refusal('checksum_mismatch', $identifier),
        ], $this->logged(self::REFUSAL));
    }

    public function test_the_fingerprint_column_is_added_once(): void
    {
        $this->assertTrue(Schema::hasColumn('backup_logs', 'checksum'));
        $migration = require base_path('addons/backup/database/migrations/2026_12_23_000000_add_checksum_to_backup_logs_table.php');

        $this->assertNull(rescue(fn () => $migration->up(), fn (Throwable $exception) => $exception->getMessage(), false));
    }

    public function test_every_message_of_a_refusal_exists_in_french_and_in_english(): void
    {
        foreach (['restore_no_recorded_checksum', 'restore_checksum_mismatch'] as $key) {
            foreach (['fr', 'en'] as $locale) {
                $this->assertTrue(trans()->hasForLocale('backup::lang.messages.'.$key, $locale), $locale.' '.$key);
            }
        }
    }

    private function keep(string $content): void
    {
        File::put(storage_path('app/kept.txt'), $content);
    }

    // A refusal says why, and leaves the database and the files as they were.
    private function assertRefused(TestResponse $response, string $message): void
    {
        $response->assertRedirect(route('admin.backups.index'));
        $this->assertSame(__('backup::lang.messages.'.$message), session('error'));
        $this->assertNull(session('success'));
        $this->assertSame([], $this->restorer->imported);
        $this->assertSame('current', File::get(storage_path('app/kept.txt')));
        $this->assertFileDoesNotExist(storage_path('app/dropped.txt'));
        $this->assertSame([], glob(storage_path('framework/backup/*')));
    }
}
