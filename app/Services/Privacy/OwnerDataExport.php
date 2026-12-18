<?php

namespace App\Services\Privacy;

use App\Enums\AccessAction;
use App\Models\Attachment;
use App\Models\Owner;
use App\Models\Pet;
use App\Services\AccessLogger;
use App\Services\Files\FileVault;
use RuntimeException;
use ZipArchive;

/**
 * An owner's full data as a ZIP: data.json plus their uploaded files (SPEC 7.2). The ZIP is
 * personal data: it is built in a temporary file, streamed to the admin and deleted.
 */
final class OwnerDataExport
{
    public function __construct(private readonly FileVault $vault, private readonly AccessLogger $accessLog) {}

    /** @return string path of a temporary ZIP file; the caller deletes it after sending */
    public function build(Owner $owner): string
    {
        $path = tempnam(sys_get_temp_dir(), 'owner-export-') ?: throw new RuntimeException('Cannot create a temporary file.');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('data.json', (string) json_encode($this->data($owner), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $temps = [];
        foreach (Attachment::query()->where('owner_id', $owner->id)->get() as $a) {
            $tmp = tempnam(sys_get_temp_dir(), 'att-') ?: throw new RuntimeException('Cannot create a temporary file.');
            $out = fopen($tmp, 'wb');
            $this->vault->streamTo($a->disk, $a->path, $a->encrypted, function (string $piece) use ($out): void {
                fwrite($out, $piece);
            });
            fclose($out);
            $zip->addFile($tmp, 'files/'.$a->id.'-'.preg_replace('/[^A-Za-z0-9._-]/', '_', $a->file_name));
            $temps[] = $tmp;
        }
        $zip->close();
        array_map('unlink', $temps);

        $this->accessLog->log(AccessAction::EXPORT, $owner, ownerId: $owner->id, details: ['document' => 'owner data export']);

        return $path;
    }

    /** @return array<string, mixed> */
    public function data(Owner $owner): array
    {
        $owner->load(['consents', 'invoices.lines', 'invoices.payments.refunds', 'appointments', 'reminders']);
        $pets = Pet::query()->where('owner_id', $owner->id)
            ->with(['weights', 'careRecords.vaccineProduct', 'visits.diagnoses', 'visits.addenda', 'labPanels.results', 'prescriptions.item'])->get();

        return [
            'exported_at' => now()->toIso8601String(),
            'owner' => $owner->only(['id', 'full_name', 'mobile', 'email', 'address', 'preferred_channel', 'secondary_contact_name', 'secondary_contact_mobile', 'notes', 'sms_opt_out_at']),
            'consents' => $owner->consents->map->only(['type', 'given', 'recorded_at', 'method'])->all(),
            'pets' => $pets->map(fn (Pet $p) => $p->toArray())->all(),
            'appointments' => $owner->appointments->map->only(['starts_at', 'status', 'source', 'notes'])->all(),
            'invoices' => $owner->invoices->map->toArray()->all(),
            'reminders' => $owner->reminders->map->only(['kind', 'due_date', 'status', 'channel'])->all(),
            'files' => Attachment::query()->where('owner_id', $owner->id)->get()->map->only(['id', 'type', 'title', 'document_date', 'file_name'])->all(),
        ];
    }
}
