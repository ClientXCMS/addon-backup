<?php

namespace App\Addons\Backup\Http\Controllers\Admin;

use App\Addons\Backup\Destinations\GoogleDriveBackupDestination;
use App\Addons\Backup\Exceptions\BackupException;
use App\Addons\Backup\Models\BackupProvider;
use App\Addons\Backup\Support\ProviderConfiguration;
use App\Http\Controllers\Admin\AbstractCrudController;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BackupProviderController extends AbstractCrudController
{
    protected string $model = BackupProvider::class;
    protected string $viewPath = 'backup_admin::providers';
    protected string $translatePrefix = 'backup::providers';
    protected string $searchField = 'name';
    protected ?string $managedPermission = 'admin.manage_backups';
    protected string $routePath = 'admin.backups.providers';

    protected function getSearchFields()
    {
        return [
            'name' => __('global.name'),
            'driver' => __('backup::providers.driver'),
        ];
    }

    protected function getIndexParams($items, string $translatePrefix)
    {
        $data = parent::getIndexParams($items, $translatePrefix);

        $card = app('settings')->getCards()->firstWhere('uuid', 'security');
        if (! $card) {
            abort(404);
        }
        $item = $card->items->firstWhere('uuid', 'backup_providers');
        $data['current_card'] = $card;
        $data['current_item'] = $item;
        return $data;
    }

    protected function getCreateParams()
    {
        $data = parent::getCreateParams();
        $data['drivers'] = $this->getDrivers();

        $card = app('settings')->getCards()->firstWhere('uuid', 'security');
        if (! $card) {
            abort(404);
        }
        $item = $card->items->firstWhere('uuid', 'backup_providers');
        $data['current_card'] = $card;
        $data['current_item'] = $item;
        return $data;
    }


    public function store(Request $request)
    {
        $this->checkPermission('create');

        $provider = BackupProvider::create($this->validated($request));
        return $this->storeRedirect($provider);
    }

    public function show(BackupProvider $provider)
    {
        $this->checkPermission('show', $provider);

        $params = [
            'item' => $provider,
            'drivers' => $this->getDrivers(),
            'logs' => $provider->logs()->limit(20)->get(),
        ];
        $card = app('settings')->getCards()->firstWhere('uuid', 'security');
        if (! $card) {
            abort(404);
        }
        $item = $card->items->firstWhere('uuid', 'backup_providers');
        $params['current_card'] = $card;
        $params['current_item'] = $item;
        return $this->showView($params);
    }

    public function update(Request $request, BackupProvider $provider)
    {
        $this->checkPermission('update', $provider);

        $provider->update($this->validated($request, $provider));
        return $this->updateRedirect($provider);
    }
    
    public function destroy(BackupProvider $provider)
    {
        $this->checkPermission('delete', $provider);

        $provider->delete();
        return $this->destroyRedirect($provider);
    }

    protected function checkPermission(string $action, ?Model $model = null)
    {
        try {
            parent::checkPermission($action, $model);
        } catch (HttpException $exception) {
            Log::warning('Backup provider action refused', [
                'action' => $action,
                'provider_id' => $model?->getKey(),
                'admin_id' => auth('admin')->id(),
            ]);

            throw $exception;
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?BackupProvider $provider = null): array
    {
        $driver = $request->validate(['driver' => ['required', 'string', Rule::in(array_keys(ProviderConfiguration::FIELDS))]])['driver'];

        // The input of a rejected form goes to the session.
        $handler = app(ExceptionHandler::class);
        if ($handler instanceof Handler) {
            $handler->dontFlash(array_map(fn (string $field) => 'configuration.'.$field, ProviderConfiguration::credentials($driver)));
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'enabled' => 'nullable',
            'frequency_hours' => 'required|integer|min:1',
            'retention_days' => 'required|integer|min:0',
        ] + ProviderConfiguration::rules($driver), [], ProviderConfiguration::attributes($driver));

        $configuration = ProviderConfiguration::complete($driver, $validated['configuration'], $provider?->driver, $provider?->configuration ?? []);
        if ($driver === 'google' && $request->has('enabled')) {
            $this->checkGoogleDrive($configuration);
        }

        return [
            'driver' => $driver,
            'enabled' => $request->has('enabled'),
            'configuration' => $configuration,
        ] + $validated;
    }

    /** @param  array<string, mixed>  $configuration */
    private function checkGoogleDrive(array $configuration): void
    {
        config(['filesystems.disks.backups' => $configuration]);
        try {
            (new GoogleDriveBackupDestination('backups'))->check();
        } catch (BackupException $exception) {
            report($exception);

            throw ValidationException::withMessages(['configuration' => $exception->getMessage()]);
        }
    }

    private function getDrivers()
    {
        return [
            'local' => 'Local',
            'ftp' => 'FTP',
            'sftp' => 'SFTP',
            's3' => 'S3',
            'google' => 'Google Drive',
        ];
    }
}
