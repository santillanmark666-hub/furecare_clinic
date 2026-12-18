<?php

namespace App\Services\Files;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Stores clinic files (PDFs, X-rays, photos) privately (SPEC 2, 7.1).
 *
 * On the local "private" disk the app encrypts contents with APP_KEY before
 * writing, 1 MB at a time so large files never sit in memory whole. Each chunk
 * is stored as one line of Laravel encrypter output. On a clinic-owned S3 bucket
 * with server-side encryption, set ATTACHMENTS_ENCRYPT=false.
 *
 * Losing APP_KEY means losing these files: see HANDOVER.md (Milestone 9).
 */
class FileVault
{
    /** Real content types accepted for uploads (checked from the bytes, not the extension). */
    public const ALLOWED_MIME_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/heic',
        'image/heif',
    ];

    public const MAX_BYTES = 25 * 1024 * 1024;

    public function __construct(private readonly Encrypter $encrypter) {}

    public function store(UploadedFile|string $source, string $directory): StoredFile
    {
        $sourcePath = $source instanceof UploadedFile ? $source->getRealPath() : $source;
        if ($sourcePath === false || ! is_file($sourcePath)) {
            throw new RuntimeException('File to store was not found.');
        }

        $disk = (string) config('vet.files.disk', 'private');
        $encrypt = (bool) config('vet.files.encrypt', true);
        $path = trim($directory, '/').'/'.Str::lower((string) Str::ulid());

        $in = fopen($sourcePath, 'rb') ?: throw new RuntimeException('Cannot read file to store.');
        $out = fopen('php://temp/maxmemory:'.(2 * 1024 * 1024), 'w+b') ?: throw new RuntimeException('Cannot open temporary file.');
        $hash = hash_init('sha256');
        $size = 0;
        $chunkBytes = (int) config('vet.files.chunk_bytes', 1024 * 1024);

        try {
            while (! feof($in)) {
                $chunk = fread($in, $chunkBytes);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                hash_update($hash, $chunk);
                $size += strlen($chunk);
                fwrite($out, $encrypt ? $this->encrypter->encryptString($chunk)."\n" : $chunk);
            }

            rewind($out);
            Storage::disk($disk)->writeStream($path, $out);
        } finally {
            fclose($in);
            fclose($out);
        }

        return new StoredFile(
            disk: $disk,
            path: $path,
            sizeBytes: $size,
            sha256: hash_final($hash),
            encrypted: $encrypt,
            mimeType: $this->detectMimeType($sourcePath),
        );
    }

    /**
     * Sends the decrypted contents to $write piece by piece (for streamed downloads).
     *
     * @param  callable(string): void  $write
     */
    public function streamTo(string $disk, string $path, bool $encrypted, callable $write): void
    {
        $stream = Storage::disk($disk)->readStream($path)
            ?? throw new RuntimeException('Stored file is missing.');

        try {
            if (! $encrypted) {
                while (! feof($stream)) {
                    $write((string) fread($stream, 1024 * 1024));
                }

                return;
            }

            while (($line = fgets($stream)) !== false) {
                $line = rtrim($line, "\n");
                if ($line !== '') {
                    $write($this->encrypter->decryptString($line));
                }
            }
        } finally {
            fclose($stream);
        }
    }

    /** Whole decrypted contents. For small files and tests; use streamTo() for downloads. */
    public function contents(string $disk, string $path, bool $encrypted): string
    {
        $buffer = '';
        $this->streamTo($disk, $path, $encrypted, function (string $piece) use (&$buffer): void {
            $buffer .= $piece;
        });

        return $buffer;
    }

    public function delete(string $disk, string $path): void
    {
        Storage::disk($disk)->delete($path);
    }

    /** Content type read from the file's bytes, so a renamed .exe is not accepted as a PDF. */
    public function detectMimeType(string $path): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        return (string) ($finfo->file($path) ?: 'application/octet-stream');
    }

    public function isAllowedType(string $path): bool
    {
        return in_array($this->detectMimeType($path), self::ALLOWED_MIME_TYPES, true);
    }
}
