<?php

namespace App\Addons\Backup\Console\Commands;

use App\Addons\Backup\Exceptions\BackupException;
use App\Addons\Backup\Models\BackupLog;
use App\Addons\Backup\Models\BackupProvider;
use App\Addons\Backup\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TrustBackupCommand extends Command
{
    protected $signature = 'backup:trust {identifier : Identifier of the archive} {--provider= : ID of the provider that stores it, when no backup log names it or when the log names another one}';

    protected $description = 'Record the fingerprint of an archive as it is stored now, so that it can be restored.';

    public function handle(BackupService $backups): int
    {
        if (! BackupLog::recordsChecksums()) {
            $this->error(__('backup::lang.trust.not_migrated'));

            return self::FAILURE;
        }

        $identifier = (string) $this->argument('identifier');
        $recorded = BackupLog::where('identifier', $identifier)->latest('id')->first();
        $provider = $this->option('provider') ? BackupProvider::find($this->option('provider')) : $recorded?->provider;
        if ($provider === null) {
            $this->error(__('backup::lang.trust.no_provider'));

            return self::FAILURE;
        }

        $destination = $backups->forProvider($provider)->getDestination();
        $descriptor = $destination->getBackup($identifier);
        if ($descriptor === null) {
            $this->error(__('backup::lang.trust.not_found', ['provider' => $provider->name]));

            return self::FAILURE;
        }

        $archive = storage_path('framework/backup/trust-'.Str::uuid().'.zip');
        try {
            $destination->downloadBackup($identifier, $archive);
            $checksum = hash_file('sha256', $archive);
        } catch (BackupException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            File::delete($archive);
        }

        $this->line(__('backup::lang.trust.summary', ['id' => $identifier, 'provider' => $provider->name, 'checksum' => $checksum]));
        $known = BackupLog::where('identifier', $identifier)->whereNotNull('checksum')->latest('id')->value('checksum');
        if (! in_array($known, [null, $checksum], true)) {
            $this->warn(__('backup::lang.trust.changed'));
        }
        if (! $this->confirm(__('backup::lang.trust.confirm'))) {
            return self::FAILURE;
        }

        $made = $descriptor->createdAt->copy()->setTimezone(config('app.timezone'));
        $log = BackupLog::firstOrNew(
            ['identifier' => $identifier, 'provider_id' => $provider->id, 'status' => 'success'],
            ['type' => $descriptor->type, 'started_at' => $made, 'completed_at' => $made]
        );
        $log->checksum = $checksum;
        $log->save();
        // The restoration reads the most recent fingerprint of the archive: the one just recorded is the only one kept.
        BackupLog::where('identifier', $identifier)->whereKeyNot($log->id)->update(['checksum' => null]);
        Log::notice('Backup archive trusted', ['identifier' => $identifier, 'provider_id' => $provider->id, 'checksum' => $checksum]);
        $this->info(__('backup::lang.trust.recorded'));

        return self::SUCCESS;
    }
}
