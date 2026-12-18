<?php

namespace App\Http\Controllers;

use App\Enums\AccessAction;
use App\Models\Attachment;
use App\Services\AccessLogger;
use App\Services\Files\FileVault;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams an uploaded file (SPEC 6.3): signed link (5 minutes), policy check,
 * decrypted on the fly, and every open or download written to the access log.
 */
class AttachmentController extends Controller
{
    public function __invoke(Request $request, Attachment $attachment, FileVault $vault, AccessLogger $accessLog): StreamedResponse
    {
        Gate::authorize('view', $attachment);

        $download = $request->boolean('download');
        $accessLog->log($download ? AccessAction::DOWNLOAD : AccessAction::VIEW, $attachment, ownerId: $attachment->owner_id);

        $disposition = ($download ? 'attachment' : 'inline').'; filename="'.addcslashes($attachment->file_name, '"\\').'"';

        return response()->stream(function () use ($vault, $attachment): void {
            $vault->streamTo($attachment->disk, $attachment->path, $attachment->encrypted, function (string $piece): void {
                echo $piece;
            });
        }, 200, [
            'Content-Type' => $attachment->mime_type,
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; object-src 'self'; frame-ancestors 'self'",
        ]);
    }
}
