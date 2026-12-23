<?php

use App\Addons\Backup\Models\BackupLog;
use App\Addons\Backup\Models\BackupProvider;
use Tests\TestCase;

require_once __DIR__.'/Fixtures/LoadsBackupAddon.php';

class BackupSeveralProvidersTest extends TestCase
{
    use LoadsBackupAddon;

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
