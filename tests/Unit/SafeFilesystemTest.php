<?php

use App\Support\SafeFilesystem;
use Illuminate\View\Compilers\BladeCompiler;

it('saves files and overwrites existing ones', function () {
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'safe-fs-'.uniqid();
    mkdir($dir);
    $file = $dir.DIRECTORY_SEPARATOR.'compiled.php';

    $fs = new SafeFilesystem;
    $fs->replace($file, 'first');
    $fs->replace($file, 'second');

    expect(file_get_contents($file))->toBe('second')
        ->and(glob($dir.DIRECTORY_SEPARATOR.'*'))->toHaveCount(1);

    $fs->deleteDirectory($dir);
});

it('is the filesystem Laravel uses for compiled templates', function () {
    expect(app('files'))->toBeInstanceOf(SafeFilesystem::class)
        ->and(app('blade.compiler'))->toBeInstanceOf(BladeCompiler::class);
    $files = (fn () => $this->files)->call(app('blade.compiler'));
    expect($files)->toBeInstanceOf(SafeFilesystem::class);
});
