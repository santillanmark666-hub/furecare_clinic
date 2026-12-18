<?php

namespace Database\Seeders;

use App\Models\Announcement;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/** One example announcement, the clinic's own year-end closure poster, so the website shows how notices look. */
class DemoAnnouncementSeeder extends Seeder
{
    public function run(): void
    {
        $path = null;
        $poster = resource_path('demo/announcement-closed.webp');
        if (is_file($poster)) {
            $path = 'announcements/demo-year-end-closure.webp';
            Storage::disk('local')->put($path, (string) file_get_contents($poster));
        }

        Announcement::query()->firstOrCreate(['title' => 'We are closed on December 18, 2026'], [
            'kind' => 'CLOSURE',
            'body' => "Closed for our Year End Thanksgiving.\nWe resume on December 19, 2026. Thank you for your continued support!",
            'image_path' => $path,
            'image_mime' => $path ? 'image/webp' : null,
            'image_alt' => 'Poster: We are closed on December 18, 2026 for our Year End Thanksgiving, resume on December 19, 2026.',
            'show_from' => '2026-12-17',
            'show_until' => '2026-12-19',
            'pinned' => true,
            'published' => true,
        ]);
    }
}
