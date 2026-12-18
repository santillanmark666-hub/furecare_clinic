<?php

namespace App\Http\Controllers;

use App\Enums\AccessAction;
use App\Models\Pet;
use App\Services\AccessLogger;
use App\Services\Care\VaccinationCertificate;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/** Shows the certificate PDF in the browser for printing; logged as PRINT (SPEC 6.4). */
class VaccinationCertificateController extends Controller
{
    public function __invoke(Pet $pet, VaccinationCertificate $certificate, AccessLogger $accessLog): Response
    {
        Gate::authorize('view', $pet);

        $accessLog->log(AccessAction::PRINT, $pet, ownerId: $pet->owner_id, details: ['document' => 'vaccination_certificate']);

        return response($certificate->pdf($pet), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.VaccinationCertificate::filename($pet).'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
