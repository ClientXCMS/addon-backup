<div class="mt-4 border-t pt-4 dark:border-gray-700" id="config-section">
    <h3 class="text-lg font-semibold text-gray-800 dark:text-gray-200 mb-4">{{ __($translatePrefix . '.configuration') }}</h3>
    @if ($errors->has('configuration*'))
    <ul role="alert" class="mb-4 text-sm text-red-700 dark:text-red-400">
        @foreach (Arr::flatten($errors->get('configuration*')) as $message)
        <li>{{ $message }}</li>
        @endforeach
    </ul>
    @endif

    <!-- Local -->
    <div class="driver-config" id="config-local" style="display:none">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                @include('admin/shared/input', ['name' => 'configuration[root]', 'label' => __($translatePrefix . '.config.root'), 'value' => old('configuration.root', $item->configuration['root'] ?? storage_path('backups'))])
            </div>
            <div>
                @include('admin/shared/input', ['name' => 'configuration[base_path]', 'label' => __($translatePrefix . '.config.base_path'), 'value' => old('configuration.base_path', $item->configuration['base_path'] ?? 'backups')])
            </div>
        </div>
    </div>

    <!-- FTP/SFTP -->
    <div class="driver-config" id="config-ftp" style="display:none">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                @include('admin/shared/input', ['name' => 'configuration[host]', 'label' => __($translatePrefix . '.config.host'), 'value' => old('configuration.host', $item->configuration['host'] ?? '')])
            </div>
            <div>
                @include('backup_admin::providers.credential', ['field' => 'username'])
            </div>
            <div>
                @include('backup_admin::providers.credential', ['field' => 'password'])
            </div>
            <div>
                @include('admin/shared/input', ['name' => 'configuration[port]', 'type' => 'number', 'label' => __($translatePrefix . '.config.port'), 'value' => old('configuration.port', $item->configuration['port'] ?? 21)])
            </div>
            <div>
                @include('admin/shared/input', ['name' => 'configuration[root]', 'label' => __($translatePrefix . '.config.root'), 'value' => old('configuration.root', $item->configuration['root'] ?? '/')])
            </div>
            <div>
                @include('admin/shared/input', ['name' => 'configuration[base_path]', 'label' => __($translatePrefix . '.config.base_path'), 'value' => old('configuration.base_path', $item->configuration['base_path'] ?? 'backups')])
            </div>
            <div class="mt-6">
                @include('admin/shared/checkbox', ['name' => 'configuration[ssl]', 'label' => __($translatePrefix . '.config.ssl'), 'checked' => old('configuration.ssl', $item->configuration['ssl'] ?? false)])
            </div>
        </div>
        <div class="mt-4 p-4 bg-yellow-50 border border-yellow-200 rounded-lg dark:bg-yellow-900/20 dark:border-yellow-800 sftp-notice" style="display:none">
            <p class="text-sm text-yellow-800 dark:text-yellow-200">
                <i class="bi bi-info-circle-fill mr-1"></i>
                SFTP support requires <code>league/flysystem-sftp-v3</code> dependency.
            </p>
        </div>
    </div>

    <!-- S3 -->
    <div class="driver-config" id="config-s3" style="display:none">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                @include('backup_admin::providers.credential', ['field' => 'key'])
            </div>
            <div>
                @include('backup_admin::providers.credential', ['field' => 'secret'])
            </div>
            <div>
                @include('admin/shared/input', ['name' => 'configuration[region]', 'label' => __($translatePrefix . '.config.region'), 'value' => old('configuration.region', $item->configuration['region'] ?? 'us-east-1')])
            </div>
            <div>
                @include('admin/shared/input', ['name' => 'configuration[bucket]', 'label' => __($translatePrefix . '.config.bucket'), 'value' => old('configuration.bucket', $item->configuration['bucket'] ?? '')])
            </div>
            <div>
                @include('admin/shared/input', ['name' => 'configuration[endpoint]', 'label' => __($translatePrefix . '.config.endpoint'), 'value' => old('configuration.endpoint', $item->configuration['endpoint'] ?? '')])
            </div>
            <div>
                @include('admin/shared/input', ['name' => 'configuration[base_path]', 'label' => __($translatePrefix . '.config.base_path'), 'value' => old('configuration.base_path', $item->configuration['base_path'] ?? 'backups')])
            </div>
            <div class="mt-6">
                @include('admin/shared/checkbox', ['name' => 'configuration[use_path_style_endpoint]', 'label' => __($translatePrefix . '.config.use_path_style_endpoint'), 'checked' => old('configuration.use_path_style_endpoint', $item->configuration['use_path_style_endpoint'] ?? false)])
            </div>
        </div>
    </div>

    <!-- Google Drive -->
    <div class="driver-config" id="config-google" style="display:none">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                @include('backup_admin::providers.credential', ['field' => 'client_id'])
            </div>
            <div>
                @include('backup_admin::providers.credential', ['field' => 'client_secret'])
            </div>
            <div class="col-span-2">
                @include('backup_admin::providers.credential', ['field' => 'refresh_token'])
            </div>
            <div>
                @include('admin/shared/input', ['name' => 'configuration[folder]', 'label' => __($translatePrefix . '.config.folder'), 'value' => old('configuration.folder', $item->configuration['folder'] ?? ''), 'help' => 'Optional Google Drive Folder ID'])
            </div>
        </div>
        <div class="mt-4 p-4 bg-blue-50 border border-blue-200 rounded-lg dark:bg-blue-900/20 dark:border-blue-800">
            <p class="text-sm text-blue-800 dark:text-blue-200">
                <i class="bi bi-info-circle-fill mr-1"></i>
                Google Drive support requires <code>masbug/flysystem-google-drive-ext</code> and <code>google/apiclient</code> dependencies.
            </p>
        </div>
    </div>

</div>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        const driverSelect = document.querySelector('select[name="driver"]');
        const sftpNotice = document.querySelector('.sftp-notice');

        function updateConfigVisibility() {
            const driver = driverSelect.value;

            // Hide all and disable their inputs
            document.querySelectorAll('.driver-config').forEach(el => {
                el.style.display = 'none';
                el.querySelectorAll('input, select, textarea').forEach(input => {
                    input.disabled = true;
                });
            });

            // Hide SFTP notice by default
            if (sftpNotice) {
                sftpNotice.style.display = 'none';
            }

            // Show selected driver config and enable its inputs
            let target = 'config-' + driver;
            if (driver === 'sftp') {
                target = 'config-ftp';
                if (sftpNotice) {
                    sftpNotice.style.display = 'block';
                }
            }

            const el = document.getElementById(target);
            if (el) {
                el.style.display = 'block';
                el.querySelectorAll('input, select, textarea').forEach(input => {
                    input.disabled = false;
                });
            }
        }

        driverSelect.addEventListener('change', updateConfigVisibility);
        updateConfigVisibility();
    });
</script>
