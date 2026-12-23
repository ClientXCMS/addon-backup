<?php

namespace App\Addons\Backup\DTO;

class StoredBackup
{
    public function __construct(
        public readonly string $identifier,
        public readonly string $checksum
    ) {}
}
