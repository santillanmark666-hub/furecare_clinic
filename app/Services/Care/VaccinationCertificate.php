<?php

namespace App\Services\Care;

use App\Enums\CareKind;
use App\Models\CareRecord;
use App\Models\Pet;
use App\Support\CurrentClinic;
use Barryvdh\DomPDF\Facade\Pdf;

/** One-page vaccination certificate for a pet (SPEC 6.4). */
final class VaccinationCertificate
{
    public function __construct(private readonly CurrentClinic $clinic) {}

    public function pdf(Pet $pet): string
    {
        $pet->loadMissing('owner');
        $records = CareRecord::query()
            ->with(['vaccineProduct', 'givenBy'])
            ->where('pet_id', $pet->id)
            ->where('kind', CareKind::VACCINE)
            ->orderBy('given_at')
            ->get();

        return Pdf::loadView('pdf.vaccination-certificate', [
            'pet' => $pet,
            'records' => $records,
            'settings' => $this->clinic->settingsOrNull(),
            'branch' => $this->clinic->branch(),
            'vet' => $records->last()?->givenBy,
        ])->setPaper('a4')->output();
    }

    public static function filename(Pet $pet): string
    {
        return 'vaccination-certificate-'.str($pet->name)->slug().'-'.now()->format('Ymd').'.pdf';
    }
}
