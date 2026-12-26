@include('admin/shared/password', [
    'name' => 'configuration['.$field.']',
    'label' => App\Addons\Backup\Support\ProviderConfiguration::label($field),
    'help' => filled($item->configuration[$field] ?? null) ? __('backup::providers.credential_saved') : null,
    'attributes' => ['autocomplete' => 'new-password'],
])
