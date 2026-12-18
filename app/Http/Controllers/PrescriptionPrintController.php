<?php

namespace App\Http\Controllers;

use App\Enums\AccessAction;
use App\Models\Prescription;
use App\Services\AccessLogger;
use App\Support\CurrentClinic;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

/** Printable prescription with the owner's instructions (SPEC 6.6); logged as PRINT. */
class PrescriptionPrintController extends Controller
{
    public function __invoke(Prescription $prescription, CurrentClinic $clinic, AccessLogger $accessLog): Response
    {
        $prescription->load(['pet.owner', 'item', 'vet', 'visit']);
        $accessLog->log(AccessAction::PRINT, $prescription, ownerId: $prescription->pet->owner_id);

        $pdf = Pdf::loadView('pdf.prescription', [
            'rx' => $prescription,
            'settings' => $clinic->settingsOrNull(),
            'branch' => $clinic->branch(),
        ])->setPaper('a5')->output();

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="prescription-'.str($prescription->pet->name)->slug().'-'.now()->format('Ymd').'.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
