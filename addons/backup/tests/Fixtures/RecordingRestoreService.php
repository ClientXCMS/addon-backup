<?php

use App\Addons\Backup\Services\RestoreService;
use Illuminate\Support\Facades\File;

// Keeps the dumps a restoration would import, and imports none.
class RecordingRestoreService extends RestoreService
{
    /** @var list<string> */
    public array $imported = [];

    /** @var list<bool> */
    public array $dropNewerTables = [];

    protected function importDatabase(string $filePath, bool $dropNewerTables = false): ?array
    {
        $this->imported[] = File::get($filePath);
        $this->dropNewerTables[] = $dropNewerTables;

        return [];
    }
}
