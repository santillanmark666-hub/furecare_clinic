<?php

namespace App\Services\Pets;

use App\Models\Pet;
use App\Services\Files\FileVault;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * Pet photos are stored like every other clinic file: in the private vault,
 * encrypted, and shown only through a signed link that expires in 5 minutes.
 *
 * pets.photo_path holds "disk|encrypted(0/1)|mime|path" so the photo can be read
 * back even if the storage settings change later.
 */
final class PetPhotos
{
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/heic', 'image/heif'];

    public function __construct(private readonly FileVault $vault) {}

    public function store(Pet $pet, UploadedFile $photo): void
    {
        $realPath = (string) $photo->getRealPath();
        $mime = $this->vault->detectMimeType($realPath);
        if (! in_array($mime, self::IMAGE_TYPES, true)) {
            throw ValidationException::withMessages(['petForm.photo' => __('validation.mimes', ['attribute' => __('owners.pet.photo'), 'values' => 'jpg, png, heic'])]);
        }

        $old = self::parse($pet->photo_path);
        $stored = $this->vault->store($photo, 'pets/photos');

        $pet->forceFill(['photo_path' => implode('|', [$stored->disk, $stored->encrypted ? '1' : '0', $stored->mimeType, $stored->path])])->save();

        if ($old !== null) {
            $this->vault->delete($old['disk'], $old['path']);
        }
    }

    public function url(Pet $pet): ?string
    {
        if ($pet->photo_path === null) {
            return null;
        }

        return URL::temporarySignedRoute('pets.photo', now()->addMinutes((int) config('vet.files.signed_url_minutes', 5)), ['pet' => $pet->id]);
    }

    /** @return array{disk: string, encrypted: bool, mime: string, path: string}|null */
    public static function parse(?string $photoPath): ?array
    {
        if ($photoPath === null || substr_count($photoPath, '|') !== 3) {
            return null;
        }

        [$disk, $encrypted, $mime, $path] = explode('|', $photoPath);

        return ['disk' => $disk, 'encrypted' => $encrypted === '1', 'mime' => $mime, 'path' => $path];
    }
}
