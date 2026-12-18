<?php

namespace App\Services\Records;

use App\Enums\AccessAction;
use App\Enums\AttachmentType;
use App\Models\Attachment;
use App\Models\LabPanel;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\Visit;
use App\Services\AccessLogger;
use App\Services\Files\FileVault;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

/**
 * PDF and image uploads (SPEC 5, 6.3): the real file type is checked (not only the
 * extension), the file is stored encrypted by the FileVault, and it is only ever
 * served through AttachmentController after a policy check, via a signed link
 * that expires within 5 minutes.
 */
final class Attachments
{
    public const MAX_KB = 25 * 1024;

    public const LINK_MINUTES = 5;

    public function __construct(
        private readonly FileVault $vault,
        private readonly AccessLogger $accessLog,
    ) {}

    public function upload(
        UploadedFile $file,
        Owner $owner,
        ?Pet $pet,
        AttachmentType $type,
        string $title,
        ?CarbonInterface $documentDate = null,
        ?Visit $visit = null,
        ?LabPanel $labPanel = null,
    ): Attachment {
        if ($pet !== null && $pet->owner_id !== $owner->id) {
            throw new InvalidArgumentException('The pet belongs to another owner.');
        }
        if (! $this->vault->isAllowedType($file->getRealPath())) {
            throw new InvalidArgumentException(__('records.upload.bad_type'));
        }

        $stored = $this->vault->store($file, 'attachments/'.now()->format('Y/m'));

        $attachment = Attachment::query()->create([
            'owner_id' => $owner->id,
            'pet_id' => $pet?->id,
            'visit_id' => $visit?->id,
            'lab_panel_id' => $labPanel?->id,
            'type' => $type,
            'title' => mb_substr(trim($title), 0, 255),
            'document_date' => ($documentDate ?? now())->toDateString(),
            'disk' => $stored->disk,
            'path' => $stored->path,
            'file_name' => mb_substr($this->safeName($file->getClientOriginalName()), 0, 255),
            'mime_type' => $stored->mimeType,
            'size_bytes' => $stored->sizeBytes,
            'sha256' => $stored->sha256,
            'encrypted' => $stored->encrypted,
            'uploaded_by_id' => auth()->id(),
        ]);

        if ($labPanel !== null && $labPanel->attachment_id === null) {
            $labPanel->forceFill(['attachment_id' => $attachment->id])->save();
        }

        $this->accessLog->log(AccessAction::UPLOAD, $attachment, ownerId: $owner->id, details: [
            'type' => $type->value,
            'size_bytes' => $stored->sizeBytes,
        ]);

        return $attachment;
    }

    /** A link to the file itself, valid for 5 minutes. */
    public function fileUrl(Attachment $attachment, bool $download = false): string
    {
        return URL::temporarySignedRoute(
            'attachments.file',
            now()->addMinutes(self::LINK_MINUTES),
            ['attachment' => $attachment->id, 'download' => $download ? 1 : 0],
        );
    }

    public function isPdf(Attachment $attachment): bool
    {
        return $attachment->mime_type === 'application/pdf';
    }

    public function isImage(Attachment $attachment): bool
    {
        return in_array($attachment->mime_type, ['image/jpeg', 'image/png'], true);
    }

    private function safeName(string $name): string
    {
        $name = preg_replace('/[^\pL\pN ._()-]+/u', '_', $name) ?? 'file';

        return trim($name, ' ._') ?: 'file';
    }
}
