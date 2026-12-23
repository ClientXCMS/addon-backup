<?php

namespace App\Addons\Backup\Models;

use App\Addons\Backup\DTO\BackupResult;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class BackupLog extends Model
{
    protected $fillable = [
        'provider_id',
        'identifier',
        'checksum',
        'status',
        'type',
        'size',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'size' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function provider(): BelongsTo
    {
        return $this->belongsTo(BackupProvider::class, 'provider_id');
    }

    // The column comes with a migration, which an update of the addon from the extensions page does not run.
    public static function recordsChecksums(): bool
    {
        return Schema::hasColumn('backup_logs', 'checksum');
    }

    public function complete(BackupResult $result): void
    {
        $this->update([
            'status' => 'success',
            'identifier' => $result->identifier,
            'type' => $result->type,
            'completed_at' => now(),
        ] + (self::recordsChecksums() ? ['checksum' => $result->checksum] : []));
    }

    public function isSuccess(): bool
    {
        return $this->status === 'success';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function isRunning(): bool
    {
        return $this->status === 'running';
    }

    public function getDurationAttribute(): ?int
    {
        if (!$this->started_at || !$this->completed_at) {
            return null;
        }
        return $this->completed_at->diffInSeconds($this->started_at);
    }
}
