<?php

use App\Addons\Backup\Models\BackupLog;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

require_once __DIR__.'/Fixtures/LoadsBackupAddon.php';

/** A backup is a success once its archive is on the storage, and leaves no copy of it on the server otherwise. */
class BackupRefusedStorageTest extends TestCase
{
    use LoadsBackupAddon;

    public function test_a_backup_the_storage_refuses_is_a_failure(): void
    {
        $member = $this->member();
        $provider = $this->provider();
        $folder = $provider->configuration['root'].'/backups';
        File::ensureDirectoryExists(dirname($folder));
        File::makeDirectory($folder, 0500);

        $this->be($member, 'admin')->post(route('admin.backups.run'), ['provider_id' => $provider->id, 'include_database' => 'on'])
            ->assertSessionMissing('success')
            ->assertSessionHas('error', __('backup::lang.messages.store_failed'));

        $log = BackupLog::sole();
        $this->assertSame(['failed', null, null], [$log->status, $log->identifier, $log->checksum]);
        $this->assertSame([], File::allFiles($folder));
        $this->assertSame([], File::allFiles(storage_path('framework/backup')));
        $causes = array_filter($this->logged, fn (array $entry) => str_contains($entry['message'], 'Unable to write file at location'));
        $this->assertCount(1, $causes);
    }

    public function test_the_message_exists_in_french_and_in_english(): void
    {
        foreach (['fr', 'en'] as $locale) {
            $this->assertTrue(trans()->hasForLocale('backup::lang.messages.store_failed', $locale));
        }
    }
}
