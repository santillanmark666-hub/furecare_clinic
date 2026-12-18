<?php

namespace App\Http\Controllers;

use App\Enums\AccessAction;
use App\Models\ClinicSettings;
use App\Models\Visit;
use App\Services\AccessLogger;
use App\Support\CurrentClinic;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The whole visit on paper: vitals, notes, diagnoses, procedures, vaccines, prescriptions with the
 * owner's instructions, lab results, files on record and addenda. Staff who may only see the reason
 * for a visit get the printout without the clinical notes. Logged as PRINT.
 */
class VisitPrintController extends Controller
{
    public function __invoke(Request $request, Visit $visit, CurrentClinic $clinic, AccessLogger $accessLog): Response
    {
        $user = $request->user();
        $visit->load(['pet.owner', 'vet', 'signedBy', 'diagnoses', 'procedures.serviceType', 'careRecords.vaccineProduct',
            'prescriptions.item', 'prescriptions.vet', 'labPanels.results', 'labPanels.template', 'attachments', 'addenda.author']);
        $showNotes = $user->can('viewNotes', $visit);

        $accessLog->log(AccessAction::PRINT, $visit, ownerId: $visit->pet->owner_id, details: ['document' => 'visit_record', 'notes' => $showNotes]);

        $pdf = Pdf::loadView('pdf.visit', [
            'visit' => $visit,
            'showNotes' => $showNotes,
            'showRx' => $user->can('prescriptions.view'),
            'showLabs' => $user->can('labs.view'),
            'showCare' => $user->can('care.view'),
            'showFiles' => $user->can('attachments.view'),
            'printedBy' => $user->name,
            // The letterhead is the branch where the visit happened, not the one being worked in.
            'settings' => ClinicSettings::query()->where('branch_id', $visit->branch_id)->first() ?? $clinic->settingsOrNull(),
            'branch' => $visit->branch ?? $clinic->branch(),
        ])->setPaper('a4')->output();

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="visit-'.str($visit->pet->name)->slug().'-'.$visit->started_at->format('Ymd').'.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
