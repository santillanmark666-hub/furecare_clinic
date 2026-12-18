<?php

namespace App\Http\Controllers;

use App\Models\Pet;
use App\Services\Files\FileVault;
use App\Services\Pets\PetPhotos;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Streams a pet photo out of the vault (signed link + policy check, SPEC 6.3). */
class PetPhotoController extends Controller
{
    public function __invoke(Pet $pet, FileVault $vault): StreamedResponse
    {
        Gate::authorize('view', $pet);

        $file = PetPhotos::parse($pet->photo_path) ?? abort(404);

        return response()->stream(function () use ($vault, $file): void {
            $vault->streamTo($file['disk'], $file['path'], $file['encrypted'], function (string $piece): void {
                echo $piece;
            });
        }, 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
