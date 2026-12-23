<?php

use App\Addons\Backup\Models\BackupProvider;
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

    public static function rolesWithoutThePermission(): array
    {
        return [
            'a role with other permissions' => [['admin.manage_extensions', 'admin.manage_settings']],
            'a role with no permission' => [[]],
        ];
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
            'driver' => 'local',
            'configuration' => ['root' => $this->sandbox.'/'.$folder, 'base_path' => 'backups', 'password' => self::CREDENTIAL],
            'enabled' => 'on',
            'frequency_hours' => 24,
            'retention_days' => 7,
        ];
    }
}
