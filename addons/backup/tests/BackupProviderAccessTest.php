<?php

use App\Addons\Backup\Models\BackupProvider;
use App\Http\Middleware\RequirePermission;
use App\Models\Admin\Admin;
use Database\Seeders\AdminSeeder;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once __DIR__.'/Fixtures/LoadsBackupAddon.php';

class BackupProviderAccessTest extends TestCase
{
    use LoadsBackupAddon;

    private const CREDENTIAL = 'credential-of-the-storage';

    private const REFUSAL = 'Backup provider action refused';

    public function test_a_member_with_the_permission_manages_the_providers(): void
    {
        $this->be($this->member(), 'admin');

        $this->assertProvidersAreManaged();
        $this->assertSame([], $this->logged(self::REFUSAL));
    }

    public function test_an_administrator_manages_the_providers(): void
    {
        $this->seed(AdminSeeder::class);
        $administrator = Admin::first();
        $administrator->role->update(['is_admin' => true]);
        $this->assertSame(0, $administrator->role->permissions()->count());
        $this->be($administrator->fresh(), 'admin');

        $this->assertProvidersAreManaged();
    }

    #[DataProvider('rolesWithoutThePermission')]
    public function test_the_list_and_the_creation_form_need_the_permission(array $permissions): void
    {
        $this->be($this->member($permissions), 'admin');

        $this->get(route('admin.backups.providers.index'))->assertForbidden();
        $this->get(route('admin.backups.providers.create'))->assertForbidden();
    }

    #[DataProvider('rolesWithoutThePermission')]
    public function test_creating_a_provider_needs_the_permission(array $permissions): void
    {
        $this->be($this->member($permissions), 'admin');

        $this->post(route('admin.backups.providers.store'), $this->form('Offsite'))->assertForbidden();

        $this->assertSame(0, BackupProvider::count());
    }

    #[DataProvider('rolesWithoutThePermission')]
    public function test_reading_a_provider_needs_the_permission(array $permissions): void
    {
        $provider = $this->provider('Offsite', ['password' => self::CREDENTIAL]);
        $this->be($this->member($permissions), 'admin');

        $this->get(route('admin.backups.providers.show', $provider))->assertForbidden()->assertDontSee(self::CREDENTIAL);
    }

    #[DataProvider('rolesWithoutThePermission')]
    public function test_changing_a_provider_needs_the_permission(array $permissions): void
    {
        $provider = $this->provider('Offsite', ['password' => self::CREDENTIAL]);
        $this->be($this->member($permissions), 'admin');

        $this->put(route('admin.backups.providers.update', $provider), $this->form('Renamed', 'elsewhere'))->assertForbidden();

        $this->assertSame('Offsite', $provider->fresh()->name);
        $this->assertSame($provider->configuration, $provider->fresh()->configuration);
    }

    #[DataProvider('rolesWithoutThePermission')]
    public function test_deleting_a_provider_needs_the_permission(array $permissions): void
    {
        $provider = $this->provider();
        $this->be($this->member($permissions), 'admin');

        $this->delete(route('admin.backups.providers.destroy', $provider))->assertForbidden();

        $this->assertNotNull($provider->fresh());
    }

    public static function rolesWithoutThePermission(): array
    {
        return [
            'a role with other permissions' => [['admin.manage_extensions', 'admin.manage_settings']],
            'a role with no permission' => [[]],
        ];
    }

    public function test_the_permission_is_asked_before_the_form_is_read(): void
    {
        $provider = $this->provider();
        $this->be($this->member(['admin.show_customers']), 'admin');

        $this->post(route('admin.backups.providers.store'), [])->assertForbidden();
        $this->put(route('admin.backups.providers.update', $provider), [])->assertForbidden();
    }

    public function test_each_refused_action_is_logged_with_the_member_and_the_provider(): void
    {
        // A core that knows adminPermission() refuses before the controller: here the controller answers alone, as on an earlier core.
        $this->withoutMiddleware(RequirePermission::class);
        $provider = $this->provider('Offsite', ['password' => self::CREDENTIAL]);
        $member = $this->member(['admin.show_customers']);
        $this->be($member, 'admin');

        $this->get(route('admin.backups.providers.index'));
        $this->get(route('admin.backups.providers.create'));
        $this->post(route('admin.backups.providers.store'), $this->form('Offsite'));
        $this->get(route('admin.backups.providers.show', $provider));
        $this->put(route('admin.backups.providers.update', $provider), $this->form('Renamed'));
        $this->delete(route('admin.backups.providers.destroy', $provider));

        $refusal = fn (string $action, ?int $provider) => ['level' => 'warning', 'action' => $action, 'provider_id' => $provider, 'admin_id' => $member->id];
        $this->assertSame([
            $refusal('showAny', null),
            $refusal('create', null),
            $refusal('create', null),
            $refusal('show', $provider->id),
            $refusal('update', $provider->id),
            $refusal('delete', $provider->id),
        ], $this->logged(self::REFUSAL));
    }

    private function assertProvidersAreManaged(): void
    {
        $this->get(route('admin.backups.providers.index'))->assertOk();
        $this->get(route('admin.backups.providers.create'))->assertOk();

        $this->post(route('admin.backups.providers.store'), $this->form('Offsite'))->assertSessionHasNoErrors();
        $provider = BackupProvider::where('name', 'Offsite')->sole();
        $this->assertSame(self::CREDENTIAL, $provider->configuration['password']);
        $this->assertTrue($provider->enabled);

        $this->get(route('admin.backups.providers.show', $provider))->assertOk()->assertSee('Offsite');

        $this->put(route('admin.backups.providers.update', $provider), $this->form('Renamed', 'elsewhere'))->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $provider->fresh()->name);
        $this->assertSame($this->sandbox.'/elsewhere', $provider->fresh()->configuration['root']);

        $this->delete(route('admin.backups.providers.destroy', $provider))->assertRedirect(route('admin.backups.providers.index'));
        $this->assertNull($provider->fresh());
    }

    private function form(string $name, string $folder = 'offsite'): array
    {
        return [
            'name' => $name,
            'driver' => 'ftp',
            'configuration' => ['host' => 'ftp.example.com', 'root' => $this->sandbox.'/'.$folder, 'base_path' => 'backups', 'password' => self::CREDENTIAL],
            'enabled' => 'on',
            'frequency_hours' => 24,
            'retention_days' => 7,
        ];
    }
}
