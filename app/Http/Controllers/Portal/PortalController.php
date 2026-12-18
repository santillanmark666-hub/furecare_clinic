<?php

namespace App\Http\Controllers\Portal;

use App\Enums\AccessAction;
use App\Enums\AppointmentStatus;
use App\Enums\AttachmentType;
use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Enums\InvoiceStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Attachment;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Pet;
use App\Services\AccessLogger;
use App\Services\Appointments\AppointmentScheduler;
use App\Services\Appointments\BookingRequests;
use App\Services\Billing\BillingDocuments;
use App\Services\Care\VaccinationCertificate;
use App\Services\Files\FileVault;
use App\Services\Owners\RecordConsents;
use App\Services\Payments\OnlinePaymentGateway;
use App\Services\Pets\CareStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The owner portal (SPEC 6.10). Everything is scoped to the signed-in owner: other owners' ids
 * answer 404. Visit summaries never include SOAP notes. Opening or downloading is access-logged.
 */
class PortalController extends Controller
{
    /** Appointments can be cancelled online up to this many hours before they start. */
    public const CANCEL_HOURS = 24;

    public function __construct(private readonly AccessLogger $accessLog) {}

    private function owner(Request $request): Owner
    {
        /** @var Owner $owner */
        $owner = $request->attributes->get('portal_owner');

        return $owner;
    }

    public function home(Request $request, OnlinePaymentGateway $gateway): View
    {
        $owner = $this->owner($request);
        $this->accessLog->log(AccessAction::VIEW, $owner, ownerId: $owner->id, details: ['portal' => true]);

        $pets = $owner->pets()->orderBy('name')->get();

        return view('portal.home', [
            'owner' => $owner,
            'pets' => $pets,
            'care' => $pets->mapWithKeys(fn (Pet $p) => [$p->id => CareStatus::for($p)]),
            'appointments' => Appointment::query()->with(['pet:id,name', 'serviceType:id,name'])->where('owner_id', $owner->id)
                ->whereIn('status', [AppointmentStatus::BOOKED, AppointmentStatus::CONFIRMED])->where('starts_at', '>=', now())->orderBy('starts_at')->get(),
            'invoices' => Invoice::query()->with('pet:id,name')->where('owner_id', $owner->id)->where('status', '!=', InvoiceStatus::DRAFT)->latest('issued_at')->limit(50)->get(),
            'online' => $gateway->isEnabled(),
            'cancelHours' => self::CANCEL_HOURS,
        ]);
    }

    public function pet(Request $request, string $pet): View
    {
        $owner = $this->owner($request);
        $pet = Pet::query()->where('owner_id', $owner->id)->findOrFail($pet);
        $this->accessLog->log(AccessAction::VIEW, $pet, ownerId: $owner->id, details: ['portal' => true]);

        return view('portal.pet', [
            'owner' => $owner,
            'pet' => $pet,
            // Summaries only: date, reason, vet and diagnoses. No SOAP notes (SPEC 6.10).
            'visits' => $pet->visits()->with(['vet:id,name', 'diagnoses'])->where('status', VisitStatus::SIGNED)->latest('started_at')->limit(50)->get(),
            'care' => $pet->careRecords()->with('vaccineProduct:id,name')->latest('given_at')->limit(100)->get(),
            'labReports' => Attachment::query()->where('owner_id', $owner->id)->where('pet_id', $pet->id)->where('type', AttachmentType::LAB_REPORT)->latest('document_date')->get(),
        ]);
    }

    public function certificate(Request $request, string $pet, VaccinationCertificate $certificate): Response
    {
        $owner = $this->owner($request);
        $pet = Pet::query()->where('owner_id', $owner->id)->findOrFail($pet);
        $this->accessLog->log(AccessAction::PRINT, $pet, ownerId: $owner->id, details: ['portal' => true, 'document' => 'vaccination certificate']);

        return response($certificate->pdf($pet), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.VaccinationCertificate::filename($pet).'"', 'Cache-Control' => 'no-store, private']);
    }

    public function file(Request $request, string $attachment, FileVault $vault): StreamedResponse
    {
        $owner = $this->owner($request);
        $file = Attachment::query()->where('owner_id', $owner->id)->where('type', AttachmentType::LAB_REPORT)->findOrFail($attachment);
        $this->accessLog->log(AccessAction::DOWNLOAD, $file, ownerId: $owner->id, details: ['portal' => true]);

        return response()->stream(function () use ($vault, $file): void {
            $vault->streamTo($file->disk, $file->path, $file->encrypted, function (string $piece): void {
                echo $piece;
            });
        }, 200, ['Content-Type' => $file->mime_type, 'Content-Disposition' => 'inline; filename="'.addcslashes($file->file_name, '"\\').'"', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; object-src 'self'; frame-ancestors 'self'"]);
    }

    public function invoice(Request $request, string $invoice, BillingDocuments $docs): Response
    {
        $owner = $this->owner($request);
        $invoice = Invoice::query()->where('owner_id', $owner->id)->where('status', '!=', InvoiceStatus::DRAFT)->findOrFail($invoice);
        $this->accessLog->log(AccessAction::PRINT, $invoice, ownerId: $owner->id, details: ['portal' => true, 'document' => 'invoice']);

        return response($docs->invoicePdf($invoice), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.BillingDocuments::invoiceFilename($invoice).'"', 'Cache-Control' => 'no-store, private']);
    }

    public function pay(Request $request, string $invoice, OnlinePaymentGateway $gateway): RedirectResponse
    {
        $owner = $this->owner($request);
        $invoice = Invoice::query()->where('owner_id', $owner->id)->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::PARTLY_PAID])->findOrFail($invoice);
        abort_unless($gateway->isEnabled(), 404);

        return redirect()->away($gateway->checkoutUrl($invoice));
    }

    public function cancel(Request $request, string $appointment, AppointmentScheduler $scheduler): RedirectResponse
    {
        $owner = $this->owner($request);
        $appointment = Appointment::query()->where('owner_id', $owner->id)->findOrFail($appointment);

        if (! in_array($appointment->status, [AppointmentStatus::BOOKED, AppointmentStatus::CONFIRMED], true) || $appointment->starts_at->lt(now()->addHours(self::CANCEL_HOURS))) {
            return back()->withErrors(['appointment' => __('portal.cannot_cancel', ['hours' => self::CANCEL_HOURS])]);
        }
        $scheduler->cancel($appointment, 'Cancelled by owner in the portal');

        return back()->with('status', __('portal.cancelled'));
    }

    public function request(Request $request, BookingRequests $bookings): RedirectResponse
    {
        $owner = $this->owner($request);
        $data = $request->validate([
            'pet_id' => ['nullable', Rule::in($owner->pets()->pluck('id')->all())],
            'pet_name' => ['nullable', 'string', 'max:120'],
            'preferred_date' => ['required', 'date', 'after_or_equal:today'],
            'preferred_time' => ['nullable', Rule::in(['MORNING', 'AFTERNOON'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $pet = ! empty($data['pet_id']) ? Pet::query()->find($data['pet_id']) : null;
        if (! $pet && blank($data['pet_name'] ?? null)) {
            return back()->withErrors(['pet_id' => __('portal.choose_pet')])->withInput();
        }
        if (! $owner->hasConsent(ConsentType::DATA_PROCESSING)) {
            return back()->withErrors(['pet_id' => __('portal.no_consent')]);
        }

        $bookings->submit([
            'owner_name' => $owner->full_name, 'mobile' => (string) $owner->mobile, 'email' => $owner->email, 'pet_name' => $pet instanceof Pet ? $pet->name : (string) ($data['pet_name'] ?? ''),
            'species' => $pet instanceof Pet ? $pet->species->value : null, 'preferred_date' => $data['preferred_date'], 'preferred_time' => $data['preferred_time'] ?? null,
            'reason' => $data['reason'] ?? null, 'consent_data' => true, 'consent_reminders' => $owner->hasConsent(ConsentType::REMINDERS),
        ]);

        return back()->with('status', __('portal.requested'));
    }

    public function profile(Request $request, RecordConsents $consents): RedirectResponse
    {
        $owner = $this->owner($request);
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'preferred_channel' => ['required', Rule::in(['SMS', 'EMAIL', 'BOTH'])],
        ]);

        try {
            $owner->forceFill(['email' => $data['email'] ? mb_strtolower($data['email']) : null, 'address' => $data['address'] ?: null, 'preferred_channel' => $data['preferred_channel']])->save();
            $consents($owner, [ConsentType::REMINDERS->value => $request->boolean('reminders')], ConsentMethod::ONLINE, now());
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['email' => $e->getMessage()]);
        }
        $this->accessLog->log(AccessAction::UPDATE, $owner, ownerId: $owner->id, details: ['portal' => true, 'change' => 'contact and reminder preferences']);

        return back()->with('status', __('portal.saved'));
    }
}
