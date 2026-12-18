<?php

namespace App\Support;

use Illuminate\Filesystem\Filesystem;

/**
 * Laravel's Filesystem with a Windows-safe replace().
 *
 * Compiled page templates are saved by writing a temp file and renaming it over the old one. On Windows
 * that rename fails with "Access is denied" while another request has the old file open, which happens when
 * two people open pages right after an update. Instead of a 500 error we retry briefly, and if another
 * request has already saved the file we simply use theirs.
 */
class SafeFilesystem extends Filesystem
{
    public function replace($path, $content, $mode = null): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            parent::replace($path, $content, $mode);

            return;
        }

        clearstatcache(true, $path);
        $path = realpath($path) ?: $path;
        $tempPath = tempnam(dirname($path), basename($path));
        @chmod($tempPath, is_null($mode) ? 0777 - umask() : $mode);
        file_put_contents($tempPath, $content);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            if (@rename($tempPath, $path)) {
                return;
            }
            clearstatcache(true, $path);
            // Another request saved the very same content a moment ago: use it.
            if (is_file($path) && @file_get_contents($path) === $content) {
                @unlink($tempPath);

                return;
            }
            usleep(50_000 * $attempt);
        }

        @unlink($tempPath);
        throw new \RuntimeException('Could not save '.basename($path).' because another program is using it. Please reload the page.');
    }
}
