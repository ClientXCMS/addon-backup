<?php

use Tests\TestCase;

require_once __DIR__.'/Fixtures/LoadsBackupAddon.php';

class BackupArchiveContentTest extends TestCase
{
    use LoadsBackupAddon;

    private const DESCRIPTION = ['uuid', 'type', 'created_at', 'app_url', 'includes_database', 'includes_storage', 'database_connection', 'filename'];

    public function test_an_archive_describes_itself_with_what_its_restoration_and_its_listing_need(): void
    {
        $member = $this->member();
        $provider = $this->provider();
        $identifier = $this->backUpFromThePage($member, $provider, ['include_database' => 'on', 'include_storage' => 'on']);

        $archive = new ZipArchive;
        $archive->open($this->archivePath($provider, $identifier));
        $inside = $archive->getFromName('backup.json');
        $archive->close();
        $beside = file_get_contents($this->archivePath($provider, $identifier, 'json'));

        $this->assertSame(self::DESCRIPTION, array_keys(json_decode($inside, true)));
        $this->assertSame([...self::DESCRIPTION, 'provider', 'disk'], array_keys(json_decode($beside, true)));

        $this->restore($member, $identifier, 'all')->assertSessionHas('success', __('backup::lang.messages.restore_all_success'));
        $this->assertSame([StubbedDumpBackupService::DUMP], $this->restorer->imported);
    }
}
