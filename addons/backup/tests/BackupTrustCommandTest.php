<?php

use App\Addons\Backup\Models\BackupLog;
use App\Addons\Backup\Models\BackupProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

require_once __DIR__.'/Fixtures/LoadsBackupAddon.php';

class BackupTrustCommandTest extends TestCase
{
    use LoadsBackupAddon;

    private const DROPPED = 'made-by-another-installation';

    public function test_an_archive_made_before_fingerprints_were_recorded_is_restored_once_trusted(): void
    {
        $this->assertArrayHasKey('backup:trust', Artisan::all());
        $member = $this->member();
        $provider = $this->provider();
        $identifier = $this->backUpFromThePage($member, $provider);
        $made = BackupLog::sole();
        $made->update(['checksum' => null, 'completed_at' => '2026-01-10 06:00:00']);
        $this->restore($member, $identifier);
        $this->assertSame(__('backup::lang.messages.restore_no_recorded_checksum'), session('error'));
        $this->assertSame([], $this->restorer->imported);

        $this->trust($identifier)
            ->expectsOutput($this->summary($provider, $identifier))
            ->doesntExpectOutput(__('backup::lang.trust.changed'))
            ->expectsConfirmation(__('backup::lang.trust.confirm'), 'yes')
            ->expectsOutput(__('backup::lang.trust.recorded'))
            ->assertSuccessful();

        $this->assertSame($this->fingerprint($provider, $identifier), BackupLog::sole()->checksum);
        $this->assertSame('2026-01-10 06:00:00', BackupLog::sole()->completed_at->toDateTimeString());
        $this->assertSame([], glob(storage_path('framework/backup/*')));
        $this->assertSame([
            ['level' => 'notice', 'identifier' => $identifier, 'provider_id' => $provider->id, 'checksum' => $this->fingerprint($provider, $identifier)],
        ], $this->logged('Backup archive trusted'));
        $this->restore($member, $identifier)->assertSessionHas('success');
        $this->assertCount(1, $this->restorer->imported);
    }

    public function test_an_archive_this_installation_did_not_create_is_restored_once_trusted_on_its_provider(): void
    {
        $this->assertArrayHasKey('backup:trust', Artisan::all());
        $member = $this->member();
        $provider = $this->provider();
        $this->dropArchive($provider, self::DROPPED, '-- dump of another installation', 'database');

        $this->trust(self::DROPPED)->expectsOutput(__('backup::lang.trust.no_provider'))->assertFailed();
        $this->trust(self::DROPPED, 'unknown')->expectsOutput(__('backup::lang.trust.no_provider'))->assertFailed();
        $this->assertSame(0, BackupLog::count());

        $this->trust(self::DROPPED, $provider->id)
            ->expectsOutput($this->summary($provider, self::DROPPED))
            ->doesntExpectOutput(__('backup::lang.trust.changed'))
            ->expectsConfirmation(__('backup::lang.trust.confirm'), 'yes')
            ->assertSuccessful();

        $log = BackupLog::sole();
        $this->assertSame([$provider->id, self::DROPPED, 'success', 'database'], [$log->provider_id, $log->identifier, $log->status, $log->type]);
        $this->assertSame('2026-01-15 08:00:00', $log->completed_at->utc()->toDateTimeString());
        $this->assertSame('2026-01-15 08:00:00', $log->started_at->utc()->toDateTimeString());
        $this->restore($member, self::DROPPED)->assertSessionHas('success');
        $this->assertSame(['-- dump of another installation'], $this->restorer->imported);
    }

    public function test_nothing_is_recorded_without_the_confirmation(): void
    {
        $this->assertArrayHasKey('backup:trust', Artisan::all());
        $member = $this->member();
        $provider = $this->provider();
        $this->dropArchive($provider, self::DROPPED, '-- dump of another installation');

        $this->trust(self::DROPPED, $provider->id)->expectsConfirmation(__('backup::lang.trust.confirm'), 'no')->assertFailed();
        $this->freshDisk();
        $this->assertSame(1, Artisan::call('backup:trust', ['identifier' => self::DROPPED, '--provider' => $provider->id, '--no-interaction' => true]));

        $this->assertSame(0, BackupLog::count());
        $this->assertSame([], $this->logged('Backup archive trusted'));
        $this->restore($member, self::DROPPED);
        $this->assertSame(__('backup::lang.messages.restore_no_recorded_checksum'), session('error'));
        $this->assertSame([], $this->restorer->imported);
    }

    public function test_an_archive_the_provider_does_not_keep_is_not_trusted(): void
    {
        $this->assertArrayHasKey('backup:trust', Artisan::all());
        $provider = $this->provider();
        $other = $this->provider('Other');
        $this->dropArchive($other, self::DROPPED, '-- kept by the other provider');

        $this->trust(self::DROPPED, $provider->id)->expectsOutput(__('backup::lang.trust.not_found', ['provider' => 'Primary']))->assertFailed();

        $this->assertSame(0, BackupLog::count());
    }

    public function test_an_archive_changed_after_it_was_trusted_is_not_restored(): void
    {
        $this->assertArrayHasKey('backup:trust', Artisan::all());
        $member = $this->member();
        $provider = $this->provider();
        $this->dropArchive($provider, self::DROPPED, '-- dump of another installation');
        $this->trust(self::DROPPED, $provider->id)->expectsConfirmation(__('backup::lang.trust.confirm'), 'yes')->assertSuccessful();
        $this->dropArchive($provider, self::DROPPED, '-- changed since');

        $this->restore($member, self::DROPPED);

        $this->assertSame(__('backup::lang.messages.restore_checksum_mismatch'), session('error'));
        $this->assertSame([], $this->restorer->imported);
    }

    public function test_the_command_says_when_the_content_of_an_archive_is_no_longer_the_recorded_one(): void
    {
        $this->assertArrayHasKey('backup:trust', Artisan::all());
        $member = $this->member();
        $provider = $this->provider();
        $identifier = $this->backUpFromThePage($member, $provider);
        $recorded = BackupLog::sole()->checksum;
        $this->trust($identifier)->doesntExpectOutput(__('backup::lang.trust.changed'))->expectsConfirmation(__('backup::lang.trust.confirm'), 'no')->assertFailed();
        $this->dropArchive($provider, $identifier, '-- changed on the storage');

        $this->trust($identifier)
            ->expectsOutput($this->summary($provider, $identifier))
            ->expectsOutput(__('backup::lang.trust.changed'))
            ->expectsConfirmation(__('backup::lang.trust.confirm'), 'no')
            ->assertFailed();
        $this->assertSame($recorded, BackupLog::sole()->checksum);

        $this->trust($identifier)->expectsConfirmation(__('backup::lang.trust.confirm'), 'yes')->assertSuccessful();
        $this->assertSame($this->fingerprint($provider, $identifier), BackupLog::sole()->checksum);
        $this->restore($member, $identifier)->assertSessionHas('success');
        $this->assertSame(['-- changed on the storage'], $this->restorer->imported);
    }

    public function test_an_archive_kept_by_another_provider_than_the_one_of_its_log_is_restored_once_trusted_there(): void
    {
        $this->assertArrayHasKey('backup:trust', Artisan::all());
        $member = $this->member();
        $keeper = $this->provider('Keeper');
        $logged = $this->provider('Logged');
        $identifier = $this->backUpFromThePage($member, $keeper);
        BackupLog::sole()->update(['provider_id' => $logged->id]);

        $this->trust($identifier)->expectsOutput(__('backup::lang.trust.not_found', ['provider' => 'Logged']))->assertFailed();
        $this->trust($identifier, 'unknown')->expectsOutput(__('backup::lang.trust.no_provider'))->assertFailed();
        $this->trust($identifier, $keeper->id)->expectsConfirmation(__('backup::lang.trust.confirm'), 'yes')->assertSuccessful();

        $this->assertSame([$logged->id, $keeper->id], BackupLog::orderBy('id')->pluck('provider_id')->all());
        $this->restore($member, $identifier)->assertSessionHas('success');
        $this->assertCount(1, $this->restorer->imported);
    }

    public function test_an_archive_trusted_again_on_another_provider_is_restored_from_it(): void
    {
        $this->assertArrayHasKey('backup:trust', Artisan::all());
        $member = $this->member();
        $first = $this->provider('First');
        $second = $this->provider('Second');
        $other = $this->backUpFromThePage($member, $first);
        $identifier = $this->backUpFromThePage($member, $first);
        File::ensureDirectoryExists(dirname($this->archivePath($second, $identifier)));
        foreach (['zip', 'json'] as $extension) {
            File::copy($this->archivePath($first, $identifier, $extension), $this->archivePath($second, $identifier, $extension));
        }

        $this->trust($identifier, $second->id)->expectsConfirmation(__('backup::lang.trust.confirm'), 'yes')->assertSuccessful();
        File::delete($this->archivePath($first, $identifier));
        $this->restore($member, $identifier)->assertSessionHas('success');
        File::copy($this->archivePath($second, $identifier), $this->archivePath($first, $identifier));
        File::delete($this->archivePath($second, $identifier));
        $this->trust($identifier, $first->id)->expectsConfirmation(__('backup::lang.trust.confirm'), 'yes')->assertSuccessful();

        $this->restore($member, $identifier)->assertSessionHas('success');
        $this->restore($member, $other)->assertSessionHas('success');
        $this->assertCount(3, $this->restorer->imported);
        $this->assertSame([$first->id => $this->fingerprint($first, $identifier), $second->id => null], BackupLog::where('identifier', $identifier)->orderBy('id')->pluck('checksum', 'provider_id')->all());
    }

    public function test_the_most_recent_log_of_an_archive_names_its_provider(): void
    {
        $this->assertArrayHasKey('backup:trust', Artisan::all());
        $member = $this->member();
        $earlier = $this->provider('Earlier');
        $latest = $this->provider('Latest');
        $identifier = $this->backUpFromThePage($member, $earlier);
        File::ensureDirectoryExists(dirname($this->archivePath($latest, $identifier)));
        foreach (['zip', 'json'] as $extension) {
            File::move($this->archivePath($earlier, $identifier, $extension), $this->archivePath($latest, $identifier, $extension));
        }
        BackupLog::create(['provider_id' => $latest->id, 'identifier' => $identifier, 'status' => 'failed']);

        $this->trust($identifier)
            ->expectsOutput($this->summary($latest, $identifier))
            ->expectsConfirmation(__('backup::lang.trust.confirm'), 'yes')
            ->assertSuccessful();

        $this->assertSame(['success', 'failed', 'success'], BackupLog::orderBy('id')->pluck('status')->all());
        $this->assertSame([null, null, $this->fingerprint($latest, $identifier)], BackupLog::orderBy('id')->pluck('checksum')->all());
    }

    public function test_the_command_says_when_an_archive_trusted_again_has_changed(): void
    {
        $member = $this->member();
        $first = $this->provider('First');
        $second = $this->provider('Second');
        $identifier = $this->backUpFromThePage($member, $first);
        File::ensureDirectoryExists(dirname($this->archivePath($second, $identifier)));
        foreach (['zip', 'json'] as $extension) {
            File::copy($this->archivePath($first, $identifier, $extension), $this->archivePath($second, $identifier, $extension));
        }
        foreach ([$second, $first] as $provider) {
            $this->freshDisk();
            $this->artisan('backup:trust', ['identifier' => $identifier, '--provider' => $provider->id])
                ->expectsConfirmation(__('backup::lang.trust.confirm'), 'yes')->assertSuccessful()->run();
        }
        $this->dropArchive($first, $identifier, '-- changed on the storage');

        $this->freshDisk();
        Artisan::call('backup:trust', ['identifier' => $identifier, '--provider' => $first->id, '--no-interaction' => true]);

        $this->assertStringContainsString(__('backup::lang.trust.changed'), Artisan::output());
    }

    public function test_the_command_asks_for_the_migration_until_the_fingerprint_column_is_added(): void
    {
        $this->assertArrayHasKey('backup:trust', Artisan::all());
        $provider = $this->provider();
        $this->dropArchive($provider, self::DROPPED, '-- dump of another installation');
        $this->withoutTheFingerprintColumn();
        $this->freshDisk();

        $exit = Artisan::call('backup:trust', ['identifier' => self::DROPPED, '--provider' => $provider->id, '--no-interaction' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString(__('backup::lang.trust.not_migrated'), Artisan::output());
        $this->assertSame(0, BackupLog::count());
    }

    public function test_every_text_of_the_command_exists_in_french_and_in_english(): void
    {
        foreach (['not_migrated', 'no_provider', 'not_found', 'summary', 'changed', 'confirm', 'recorded'] as $key) {
            foreach (['fr', 'en'] as $locale) {
                $this->assertTrue(trans()->hasForLocale('backup::lang.trust.'.$key, $locale), $locale.' '.$key);
            }
        }
    }

    private function trust(string $identifier, int|string|null $provider = null): PendingCommand
    {
        $this->freshDisk();

        return $this->artisan('backup:trust', ['identifier' => $identifier] + ($provider === null ? [] : ['--provider' => $provider]));
    }

    private function fingerprint(BackupProvider $provider, string $identifier): string
    {
        return hash_file('sha256', $this->archivePath($provider, $identifier));
    }

    private function summary(BackupProvider $provider, string $identifier): string
    {
        return __('backup::lang.trust.summary', ['id' => $identifier, 'provider' => $provider->name, 'checksum' => $this->fingerprint($provider, $identifier)]);
    }
}
