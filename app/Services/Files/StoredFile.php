<?php

namespace App\Services\Files;

/** Where and how FileVault stored a file; copied onto the Attachment row. */
final readonly class StoredFile
{
    public function __construct(
        public string $disk,
        public string $path,
        public int $sizeBytes,
        public string $sha256,
        public bool $encrypted,
        public string $mimeType,
    ) {}
}
