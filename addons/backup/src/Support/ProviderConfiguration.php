<?php

namespace App\Addons\Backup\Support;

use Illuminate\Validation\ValidationException;

final class ProviderConfiguration
{
    private const TEXT = ['nullable', 'string', 'max:255'];

    private const CREDENTIAL = ['nullable', 'string', 'max:4096'];

    private const SWITCH = ['nullable', 'in:true,false,on,1,0'];

    private const SERVER = [
        'host' => self::TEXT,
        'username' => self::CREDENTIAL,
        'password' => self::CREDENTIAL,
        'port' => ['nullable', 'integer', 'between:1,65535'],
        'root' => self::TEXT,
        'base_path' => self::TEXT,
        'ssl' => self::SWITCH,
    ];

    public const FIELDS = [
        'local' => ['root' => self::TEXT, 'base_path' => self::TEXT],
        'ftp' => self::SERVER,
        'sftp' => self::SERVER,
        's3' => [
            'key' => self::CREDENTIAL,
            'secret' => self::CREDENTIAL,
            'region' => self::TEXT,
            'bucket' => self::TEXT,
            'endpoint' => ['nullable', 'url:http,https', 'max:255'],
            'base_path' => self::TEXT,
            'use_path_style_endpoint' => self::SWITCH,
        ],
        'google' => [
            'client_id' => self::CREDENTIAL,
            'client_secret' => self::CREDENTIAL,
            'refresh_token' => self::CREDENTIAL,
            'folder' => ['nullable', 'string', 'max:255', 'alpha_dash:ascii'],
        ],
    ];

    /** @return array<string, list<string>> */
    public static function rules(string $driver): array
    {
        return ['configuration' => ['required', 'array:'.implode(',', array_keys(self::FIELDS[$driver]))]] + self::prefixed(self::FIELDS[$driver]);
    }

    /** @return array<string, string> */
    public static function attributes(string $driver): array
    {
        $fields = array_keys(self::FIELDS[$driver]);

        return ['configuration' => __('backup::providers.configuration')] + self::prefixed(array_combine($fields, array_map(self::label(...), $fields)));
    }

    public static function label(string $field): string
    {
        return __('backup::providers.config.'.($field === 'client_id' ? 'id' : $field));
    }

    /** @return list<string> */
    public static function credentials(string $driver): array
    {
        return array_keys(self::FIELDS[$driver] ?? [], self::CREDENTIAL, true);
    }

    /**
     * The configuration to save: a credential left empty keeps its saved value, for the destination it was saved for only.
     *
     * @param  array<string, mixed>  $sent
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    public static function complete(string $driver, array $sent, ?string $savedDriver = null, array $saved = []): array
    {
        $moved = $driver !== $savedDriver;
        foreach (['host', 'port', 'endpoint'] as $field) {
            $moved = $moved || (string) ($sent[$field] ?? '') !== (string) ($saved[$field] ?? '');
        }

        $needed = [];
        foreach (self::credentials($driver) as $field) {
            if (filled($sent[$field] ?? null) || blank($saved[$field] ?? null)) {
                continue;
            }
            if ($moved) {
                $needed[$field] = __('backup::providers.credential_needed', ['field' => self::label($field)]);
            }
            $sent[$field] = $saved[$field];
        }
        foreach ($driver === 'google' ? self::credentials($driver) : [] as $field) {
            if (blank($sent[$field] ?? null)) {
                $needed[$field] ??= __('validation.required', ['attribute' => self::label($field)]);
            }
        }
        if ($needed !== []) {
            throw ValidationException::withMessages(self::prefixed($needed));
        }

        foreach (array_keys(self::FIELDS[$driver], self::SWITCH, true) as $field) {
            $sent[$field] = filter_var($sent[$field] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        return array_filter($sent, fn ($value) => $value !== null);
    }

    private static function prefixed(array $fields): array
    {
        return array_combine(array_map(fn (string $field) => 'configuration.'.$field, array_keys($fields)), $fields);
    }
}
