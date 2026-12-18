<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serves the picture of an announcement that is currently visible. Public by design: announcements hold no personal data. */
class AnnouncementImageController extends Controller
{
    public function __invoke(Announcement $announcement): StreamedResponse
    {
        abort_unless($announcement->image_path && $announcement->isVisibleNow(), 404);
        abort_unless(Storage::disk('local')->exists($announcement->image_path), 404);

        return Storage::disk('local')->response($announcement->image_path, null, [
            'Content-Type' => $announcement->image_mime ?: 'image/jpeg',
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'",
        ]);
    }
}
