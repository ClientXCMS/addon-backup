<?php

use App\Addons\Backup\Models\BackupLog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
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

    public function test_the_fingerprint_column_is_added_once(): void
    {
        $this->assertTrue(Schema::hasColumn('backup_logs', 'checksum'));
        $migration = require base_path('addons/backup/database/migrations/2026_12_23_000000_add_checksum_to_backup_logs_table.php');

        $this->assertNull(rescue(fn () => $migration->up(), fn (Throwable $exception) => $exception->getMessage(), false));
    }

    private function keep(string $content): void
    {
        File::put(storage_path('app/kept.txt'), $content);
    }
}
