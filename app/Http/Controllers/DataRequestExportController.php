<?php

namespace App\Http\Controllers;

use App\Enums\DataRequestStatus;
use App\Models\DataRequest;
use App\Services\Privacy\OwnerDataExport;
use Symfony\Component\HttpFoundation\Response;

/** Downloads an owner's full data as a ZIP for a data request, then deletes the temporary file (SPEC 7.2). */
class DataRequestExportController extends Controller
{
    public function __invoke(DataRequest $dataRequest, OwnerDataExport $export): Response
    {
        $owner = $dataRequest->owner;
        abort_unless(auth()->user()?->can('anonymise', $owner), 403);

        $path = $export->build($owner);
        $dataRequest->forceFill(['status' => DataRequestStatus::DONE, 'handled_by_id' => auth()->id(), 'completed_at' => now()])->save();

        return response()->download($path, 'owner-data-export.zip', ['Cache-Control' => 'no-store, private'])->deleteFileAfterSend(true);
    }
}
