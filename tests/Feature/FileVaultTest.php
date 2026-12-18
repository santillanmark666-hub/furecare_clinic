<?php

use App\Services\Files\FileVault;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('private');
});

function tempFileWith(string $contents): string
{
    $path = tempnam(sys_get_temp_dir(), 'vet');
    file_put_contents($path, $contents);

    return $path;
}

it('encrypts files at rest and decrypts them back exactly', function () {
    // A minimal PDF header plus more than one chunk of data.
    config(['vet.files.chunk_bytes' => 1024]);
    $contents = "%PDF-1.4\n".random_bytes(5000);
    $source = tempFileWith($contents);

    $stored = app(FileVault::class)->store($source, 'attachments/test');

    expect($stored->encrypted)->toBeTrue()
        ->and($stored->sizeBytes)->toBe(strlen($contents))
        ->and($stored->sha256)->toBe(hash('sha256', $contents))
        ->and($stored->mimeType)->toBe('application/pdf')
        ->and($stored->path)->not->toContain(basename($source));

    $onDisk = Storage::disk('private')->get($stored->path);
    expect($onDisk)->not->toContain('%PDF-1.4');

    expect(app(FileVault::class)->contents($stored->disk, $stored->path, true))->toBe($contents);
});

it('stores files unencrypted only when told to (S3 with server-side encryption)', function () {
    config(['vet.files.encrypt' => false]);
    $source = tempFileWith('plain bytes');

    $stored = app(FileVault::class)->store($source, 'attachments/test');

    expect($stored->encrypted)->toBeFalse()
        ->and(Storage::disk('private')->get($stored->path))->toBe('plain bytes');
});

it('checks the real file type, not the extension', function () {
    $fakePdf = tempFileWith("MZ\x90\x00 this is really a Windows program");
    rename($fakePdf, $fakePdf.'.pdf');

    expect(app(FileVault::class)->isAllowedType($fakePdf.'.pdf'))->toBeFalse();

    $realPdf = tempFileWith("%PDF-1.7\n%âãÏÓ\n1 0 obj\n<<>>\nendobj\n");
    expect(app(FileVault::class)->isAllowedType($realPdf))->toBeTrue();
});
