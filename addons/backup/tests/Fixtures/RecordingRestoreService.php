<?php

use App\Addons\Backup\Services\RestoreService;
use Illuminate\Support\Facades\File;

// Keeps the dumps a restoration would import, and imports none.
class RecordingRestoreService extends RestoreService
{
    /** @var list<string> */
    public array $imported = [];

    protected function importDatabase(string $filePath): void
    {
        $this->imported[] = File::get($filePath);
    }
}
