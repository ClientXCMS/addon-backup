<?php

use App\Addons\Backup\Models\BackupProvider;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once __DIR__.'/Fixtures/LoadsBackupAddon.php';

class BackupProviderCredentialsTest extends TestCase
{
    use LoadsBackupAddon;

    private const FTP = ['host' => 'ftp.example.com', 'port' => '21', 'username' => 'saved-username', 'password' => 'saved-password', 'root' => '/', 'base_path' => 'backups'];

    private const S3 = ['key' => 'saved-key', 'secret' => 'saved-secret', 'region' => 'eu-west-3', 'bucket' => 'archives', 'endpoint' => 'https://s3.example.com'];

    private const GOOGLE = ['client_id' => 'saved-client-id', 'client_secret' => 'saved-client-secret', 'refresh_token' => 'saved-refresh-token', 'folder' => 'archives'];

    public static function drivers(): array
    {
        return [
            'ftp' => ['ftp', self::FTP, ['username', 'password']],
            'sftp' => ['sftp', ['port' => '22'] + self::FTP, ['username', 'password']],
            's3' => ['s3', self::S3, ['key', 'secret']],
            'google' => ['google', self::GOOGLE, ['client_id', 'client_secret', 'refresh_token']],
        ];
    }

    #[DataProvider('drivers')]
    public function test_the_form_of_a_provider_shows_its_settings_without_its_credentials(string $driver, array $configuration, array $credentials): void
    {
        $provider = $this->saved($driver, $configuration);

        $page = $this->be($this->member(), 'admin')->get(route('admin.backups.providers.show', $provider))->assertOk();

        foreach ($configuration as $field => $value) {
            if (in_array($field, $credentials, true)) {
                $page->assertDontSee($value, false);
            } else {
                $page->assertSee('value="'.$value.'"', false);
            }
        }
        $this->assertSame(count($credentials), substr_count($page->getContent(), e(__('backup::providers.credential_saved'))));
    }

    #[DataProvider('drivers')]
    public function test_a_credential_left_empty_keeps_its_saved_value(string $driver, array $configuration, array $credentials): void
    {
        $provider = $this->saved($driver, $configuration);

        $this->change($provider, array_fill_keys($credentials, '') + $configuration)->assertSessionHasNoErrors();

        $this->assertSame('Renamed', $provider->fresh()->name);
        $this->assertEquals($configuration, array_intersect_key($provider->fresh()->configuration, $configuration));
    }

    #[DataProvider('drivers')]
    public function test_a_credential_typed_again_replaces_the_saved_one_alone(string $driver, array $configuration, array $credentials): void
    {
        $provider = $this->saved($driver, $configuration);
        $replaced = array_pop($credentials);
        $this->drive->credentials['refresh_token'] = 'typed-again';

        $this->change($provider, [$replaced => 'typed-again'] + array_fill_keys($credentials, '') + $configuration)->assertSessionHasNoErrors();

        $this->assertEquals([$replaced => 'typed-again'] + $configuration, array_intersect_key($provider->fresh()->configuration, $configuration));
    }

    public static function otherDestinations(): array
    {
        return [
            'another host' => ['ftp', self::FTP, 'ftp', ['host' => 'other.example.com'], ['username', 'password']],
            'another port' => ['ftp', self::FTP, 'ftp', ['port' => '2121'], ['username', 'password']],
            'another protocol' => ['ftp', self::FTP, 'sftp', [], ['username', 'password']],
            'another endpoint' => ['s3', self::S3, 's3', ['endpoint' => 'https://other.example.com'], ['key', 'secret']],
        ];
    }

    #[DataProvider('otherDestinations')]
    public function test_the_credentials_are_typed_again_for_another_destination(string $driver, array $configuration, string $newDriver, array $change, array $credentials): void
    {
        $provider = $this->saved($driver, $configuration);
        $sent = $change + array_fill_keys($credentials, '') + $configuration;

        $this->change($provider, $sent, $newDriver)->assertSessionHasErrors(array_map(fn (string $field) => 'configuration.'.$field, $credentials));
        $this->assertSame($configuration, $provider->fresh()->configuration);
        $this->assertSame($driver, $provider->fresh()->driver);

        $this->change($provider, array_fill_keys($credentials, 'typed-again') + $sent, $newDriver)->assertSessionHasNoErrors();
        $this->assertSame('typed-again', $provider->fresh()->configuration[$credentials[0]]);
        $this->assertSame($newDriver, $provider->fresh()->driver);
    }

    public function test_a_provider_moved_to_another_driver_keeps_nothing_of_the_former_one(): void
    {
        $provider = $this->saved('ftp', self::FTP);

        $this->change($provider, ['root' => '/srv/archives', 'base_path' => 'site'], 'local')->assertSessionHasNoErrors();

        $this->assertSame(['root' => '/srv/archives', 'base_path' => 'site'], $provider->fresh()->configuration);
    }

    public static function refusedConfigurations(): array
    {
        return [
            'a field of another driver' => ['local', ['root' => '/srv', 'password' => 'typed'], 'configuration'],
            'a field no driver has' => ['ftp', ['visibility' => 'public'] + self::FTP, 'configuration'],
            'a list where a text is expected' => ['ftp', ['host' => ['ftp.example.com']] + self::FTP, 'configuration.host'],
            'a port out of range' => ['ftp', ['port' => '65536'] + self::FTP, 'configuration.port'],
            'an endpoint that is not a web address' => ['s3', ['endpoint' => 'file:///srv'] + self::S3, 'configuration.endpoint'],
            'a switch that is neither on nor off' => ['ftp', ['ssl' => 'perhaps'] + self::FTP, 'configuration.ssl'],
        ];
    }

    #[DataProvider('refusedConfigurations')]
    public function test_a_configuration_holds_the_fields_of_its_driver_only(string $driver, array $configuration, string $error): void
    {
        $this->be($this->member(), 'admin');
        $provider = $this->saved('ftp', self::FTP);

        $this->post(route('admin.backups.providers.store'), $this->form($driver, $configuration))->assertSessionHasErrors($error);
        $this->change($provider, $configuration, $driver)->assertSessionHasErrors($error);

        $this->assertSame(1, BackupProvider::count());
        $this->assertSame(self::FTP, $provider->fresh()->configuration);
    }

    public function test_an_unknown_driver_is_refused(): void
    {
        $this->be($this->member(), 'admin');

        foreach (['webdav', ['ftp']] as $driver) {
            $this->post(route('admin.backups.providers.store'), ['driver' => $driver] + $this->form('ftp', self::FTP))->assertSessionHasErrors('driver');
        }

        $this->assertSame(0, BackupProvider::count());
    }

    public function test_a_switch_is_saved_as_a_boolean(): void
    {
        $this->be($this->member(), 'admin');

        $this->post(route('admin.backups.providers.store'), $this->form('ftp', ['ssl' => 'true'] + self::FTP))->assertSessionHasNoErrors();

        $provider = BackupProvider::sole();
        $this->assertTrue($provider->configuration['ssl']);
        $this->change($provider, self::FTP)->assertSessionHasNoErrors();
        $this->assertFalse($provider->fresh()->configuration['ssl']);
    }

    public function test_a_rejected_form_comes_back_filled_in_without_the_credentials_typed(): void
    {
        $this->be($this->member(), 'admin');
        $form = route('admin.backups.providers.create');

        $this->from($form)->post(route('admin.backups.providers.store'), $this->form('ftp', ['host' => 'typed.example.com', 'port' => '0'] + self::FTP))->assertRedirect($form);

        $this->assertSame('typed.example.com', session()->getOldInput('configuration.host'));
        $this->assertNull(session()->getOldInput('configuration.username'));
        $this->assertNull(session()->getOldInput('configuration.password'));
        $refusal = session('errors')->first('configuration.port');
        $this->get($form)->assertOk()
            ->assertSee('typed.example.com')
            ->assertSee($refusal)
            ->assertDontSee(self::FTP['username'])
            ->assertDontSee(self::FTP['password']);
    }

    public function test_the_messages_about_the_credentials_exist_in_french_and_in_english(): void
    {
        foreach (['credential_saved', 'credential_needed'] as $key) {
            foreach (['fr', 'en'] as $locale) {
                $this->assertTrue(trans()->hasForLocale('backup::providers.'.$key, $locale), $key.' in '.$locale);
            }
        }
    }

    private function saved(string $driver, array $configuration): BackupProvider
    {
        $this->drive->folder('archives');
        $provider = $this->provider('Offsite');
        $provider->update(['driver' => $driver, 'configuration' => $configuration]);

        return $provider;
    }

    private function change(BackupProvider $provider, array $configuration, ?string $driver = null): TestResponse
    {
        return $this->be($this->member(), 'admin')->put(route('admin.backups.providers.update', $provider), $this->form($driver ?? $provider->driver, $configuration));
    }

    private function form(string $driver, array $configuration): array
    {
        return [
            'name' => 'Renamed',
            'driver' => $driver,
            'configuration' => $configuration,
            'enabled' => 'on',
            'frequency_hours' => 24,
            'retention_days' => 7,
        ];
    }
}
