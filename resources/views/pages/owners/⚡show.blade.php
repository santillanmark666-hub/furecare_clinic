<?php

use App\Enums\AccessAction;
use App\Enums\AttachmentType;
use App\Enums\AppointmentStatus;
use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Enums\InvoiceStatus;
use App\Enums\PetStatus;
use App\Livewire\Forms\OwnerForm;
use App\Livewire\Forms\PetForm;
use App\Models\Attachment;
use App\Models\ConsentRecord;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\WeightRecord;
use App\Services\AccessLogger;
use App\Services\Owners\RecordConsents;
use App\Services\Pets\CareStatus;
use App\Services\Pets\ChangePetStatus;
use App\Services\Pets\PetPhotos;
use App\Services\Pets\PetTimeline;
use App\Services\Records\Attachments;
use App\Services\Visits\VisitRecorder;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/*
 * Owner profile page (SPEC 6.2), the clinic's main screen. Milestone 1: header,
 * consents and pet cards with weights. Medical records, billing and uploads are
 * added to this page in later milestones.
 */
new class extends Component {
    use WithFileUploads;

    #[Locked]
    public string $ownerId;

    public OwnerForm $ownerForm;

    public PetForm $petForm;

    /** Pet whose weight history / status dialog is open. */
    public ?string $activePetId = null;

    public string $weightKg = '';

    public string $weightDate = '';

    public string $newStatus = 'DECEASED';

    public string $statusDate = '';

    public bool $consentDataProcessing = false;

    public bool $consentReminders = false;

    public string $consentMethod = 'PAPER_FORM';

    /** Medical records section: which pet and which record type (SPEC 6.3). */
    public ?string $recordsPetId = 'all'; // start with every pet, as the picker shows (U.43)

    public string $recordsType = '';

    /** Date range filter for the records section (SPEC 6.2). */
    public string $recordsFrom = '';

    public string $recordsTo = '';

    /** Entry expanded in place, as "type:id". */
    public ?string $openEntry = null;

    /** Lab compare view: the template id and pet being compared. */
    public ?string $compareTemplateId = null;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $upload = null;

    public ?string $uploadPetId = null;

    public string $uploadType = 'LAB_REPORT';

    public string $uploadTitle = '';

    public string $uploadDate = '';

    public function mount(Owner $owner, AccessLogger $accessLog): void
    {
        $this->authorize('view', $owner);
        $this->ownerId = $owner->id;

        // Every opening of the page is logged (SPEC 6.2).
        $accessLog->log(AccessAction::VIEW, $owner);
    }

    public function rendering(\Illuminate\View\View $view): void
    {
        $view->title($this->owner->full_name);
    }

    #[Computed]
    public function owner(): Owner
    {
        return Owner::query()
            ->with([
                'consents.recordedBy',
                'pets' => fn ($q) => $q->orderByRaw("CASE status WHEN 'ACTIVE' THEN 0 ELSE 1 END")->orderBy('name'),
                'pets.latestWeight',
                'pets.careRecords.vaccineProduct',
            ])
            ->findOrFail($this->ownerId);
    }

    #[Computed]
    public function balance(): int
    {
        return (int) $this->owner->invoices()
            ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::PARTLY_PAID])
            ->sum('balance');
    }

    /** Invoice expanded in the billing section. */
    public ?string $openInvoiceId = null;

    /** @return \Illuminate\Support\Collection<int, \App\Models\Invoice> */
    #[Computed]
    public function invoices(): \Illuminate\Support\Collection
    {
        if (! auth()->user()->can('billing.view')) {
            return collect();
        }

        return $this->owner->invoices()
            ->with(['pet:id,name', 'lines', 'payments.refunds', 'payments.receivedBy'])
            ->orderByRaw('issued_at IS NULL desc')
            ->orderByDesc('issued_at')
            ->orderByDesc('created_at')
            ->limit(200)
            ->get()
            ->toBase();
    }

    public function toggleInvoice(string $id): void
    {
        $this->openInvoiceId = $this->openInvoiceId === $id ? null : $id;
    }

    /** Front desk turns the owner portal on or off for this owner (SPEC 6.10: linked by front desk). */
    public function togglePortal(): void
    {
        abort_unless((bool) config('vet.owner_portal'), 404);
        $this->authorize('update', $this->owner);
        $enable = $this->owner->portal_enabled_at === null;
        if ($enable && blank($this->owner->mobile) && blank($this->owner->email)) {
            Flux::toast(__('portal.staff.needs_contact'), variant: 'danger');

            return;
        }
        $this->owner->forceFill(['portal_enabled_at' => $enable ? now() : null])->save();
        app(\App\Services\AccessLogger::class)->log(\App\Enums\AccessAction::UPDATE, $this->owner, ownerId: $this->owner->id, details: ['change' => $enable ? 'portal enabled' : 'portal disabled']);
        Flux::toast($enable ? __('portal.staff.enabled') : __('portal.staff.disabled'), variant: 'success');
    }

    public function emailBillingDocument(string $type, string $id): void
    {
        $this->authorize('billing.view');
        $email = $this->owner->email;
        if (blank($email)) {
            Flux::toast(__('billing.no_email'), variant: 'warning');

            return;
        }

        $docs = app(\App\Services\Billing\BillingDocuments::class);
        $clinic = (string) app(\App\Support\CurrentClinic::class)->settings()->clinic_name;
        if ($type === 'receipt') {
            $payment = \App\Models\Payment::query()->whereHas('invoice', fn ($q) => $q->where('owner_id', $this->owner->id))->findOrFail($id);
            $mail = new \App\Mail\BillingDocumentMail(__('billing.mail_subject_receipt', ['clinic' => $clinic]), 'receipt', $clinic, $docs->receiptPdf($payment), \App\Services\Billing\BillingDocuments::receiptFilename($payment));
            $entity = $payment;
        } else {
            $invoice = \App\Models\Invoice::query()->where('owner_id', $this->owner->id)->whereNotNull('number')->findOrFail($id);
            $mail = new \App\Mail\BillingDocumentMail(__('billing.mail_subject_invoice', ['number' => $invoice->number, 'clinic' => $clinic]), 'invoice', $clinic, $docs->invoicePdf($invoice), \App\Services\Billing\BillingDocuments::invoiceFilename($invoice));
            $entity = $invoice;
        }

        \Illuminate\Support\Facades\Mail::to($email)->send($mail);
        app(AccessLogger::class)->log(\App\Enums\AccessAction::EXPORT, $entity, ownerId: $this->owner->id, details: ['document' => $type, 'channel' => 'email']);
        Flux::toast(__('billing.emailed', ['email' => $email]), variant: 'success');
    }

    #[Computed]
    public function noShows(): int
    {
        return $this->owner->appointments()->where('status', AppointmentStatus::NO_SHOW)->count();
    }

    #[Computed]
    public function activePet(): ?Pet
    {
        return $this->activePetId === null ? null : $this->owner->pets->firstWhere('id', $this->activePetId);
    }

    /** @return Collection<int, WeightRecord> */
    #[Computed]
    public function weights(): Collection
    {
        if ($this->activePetId === null) {
            return new Collection;
        }

        return WeightRecord::query()->with('recordedBy')
            ->where('pet_id', $this->activePetId)
            ->orderByDesc('recorded_at')
            ->get();
    }

    public function careStatus(Pet $pet): CareStatus
    {
        return CareStatus::for($pet);
    }

    public function photoUrl(Pet $pet): ?string
    {
        return app(PetPhotos::class)->url($pet);
    }

    // --- Owner details -------------------------------------------------------

    public function editOwner(): void
    {
        $this->authorize('update', $this->owner);
        $this->ownerForm->resetValidation();
        $this->ownerForm->fillFrom($this->owner);
        Flux::modal('edit-owner')->show();
    }

    public function saveOwner(AccessLogger $accessLog): void
    {
        $owner = $this->owner;
        $this->authorize('update', $owner);

        $owner->fill($this->ownerForm->payload());
        $changed = array_keys($owner->getDirty());
        $owner->save();

        if ($changed !== []) {
            $accessLog->log(AccessAction::UPDATE, $owner, details: ['changed' => $changed]);
        }

        unset($this->owner);
        Flux::modal('edit-owner')->close();
        Flux::toast(text: __('owners.profile.saved'), variant: 'success');
    }

    // --- Consent ---------------------------------------------------------------

    public function editConsent(): void
    {
        $this->authorize('update', $this->owner);
        $this->consentDataProcessing = $this->owner->hasConsent(ConsentType::DATA_PROCESSING);
        $this->consentReminders = $this->owner->hasConsent(ConsentType::REMINDERS);
        $this->consentMethod = 'PAPER_FORM';
        Flux::modal('consent')->show();
    }

    public function saveConsent(RecordConsents $recordConsents): void
    {
        $this->authorize('update', $this->owner);
        $this->validate([
            'consentDataProcessing' => ['boolean'],
            'consentReminders' => ['boolean'],
            'consentMethod' => ['required', Rule::in([ConsentMethod::PAPER_FORM->value, ConsentMethod::VERBAL->value])],
        ]);

        $written = $recordConsents($this->owner, [
            'DATA_PROCESSING' => $this->consentDataProcessing,
            'REMINDERS' => $this->consentReminders,
        ], ConsentMethod::from($this->consentMethod), now());

        unset($this->owner);
        Flux::modal('consent')->close();
        Flux::toast(text: __($written > 0 ? 'owners.consent.saved' : 'owners.consent.unchanged'));
    }

    // --- Pets --------------------------------------------------------------------

    public function addPet(): void
    {
        $this->authorize('create', Pet::class);
        $this->petForm->reset();
        $this->petForm->resetValidation();
        Flux::modal('pet-form')->show();
    }

    public function editPet(string $petId): void
    {
        $pet = $this->findPet($petId);
        $this->authorize('update', $pet);
        $this->petForm->resetValidation();
        $this->petForm->fillFrom($pet);
        Flux::modal('pet-form')->show();
    }

    public function savePet(AccessLogger $accessLog, PetPhotos $photos): void
    {
        $existing = $this->petForm->petId ? $this->findPet($this->petForm->petId) : null;
        $existing ? $this->authorize('update', $existing) : $this->authorize('create', Pet::class);

        $data = $this->petForm->payload();

        $pet = DB::transaction(function () use ($existing, $data, $accessLog): Pet {
            if ($existing) {
                $existing->fill($data);
                $changed = array_keys($existing->getDirty());
                $existing->save();
                if ($changed !== []) {
                    $accessLog->log(AccessAction::UPDATE, $existing, ownerId: $this->ownerId, details: ['changed' => $changed]);
                }

                return $existing;
            }

            $pet = Pet::query()->create($data + ['owner_id' => $this->ownerId]);
            $accessLog->log(AccessAction::CREATE, $pet, ownerId: $this->ownerId);

            return $pet;
        });

        if ($this->petForm->photo !== null) {
            $photos->store($pet, $this->petForm->photo);
            $accessLog->log(AccessAction::UPLOAD, $pet, ownerId: $this->ownerId, details: ['file' => 'photo']);
        }

        unset($this->owner);
        $this->petForm->reset();
        Flux::modal('pet-form')->close();
        Flux::toast(text: __('owners.pet.saved', ['name' => $pet->name]), variant: 'success');
    }

    public function openStatus(string $petId): void
    {
        $pet = $this->findPet($petId);
        $this->authorize('update', $pet);
        $this->activePetId = $pet->id;
        $this->newStatus = $pet->isActive() ? 'DECEASED' : 'ACTIVE';
        $this->statusDate = now()->toDateString();
        $this->resetValidation();
        Flux::modal('pet-status')->show();
    }

    public function saveStatus(ChangePetStatus $changeStatus): void
    {
        $pet = $this->findPet((string) $this->activePetId);
        $this->authorize('update', $pet);
        $this->validate([
            'newStatus' => ['required', Rule::enum(PetStatus::class)],
            'statusDate' => ['required', 'date', 'before_or_equal:today'],
        ]);

        $status = PetStatus::from($this->newStatus);
        $cancelled = $changeStatus($pet, $status, CarbonImmutable::parse($this->statusDate));

        unset($this->owner);
        Flux::modal('pet-status')->close();
        Flux::toast(text: __('owners.pet_status.done', [
            'name' => $pet->name,
            'status' => mb_strtolower(__('owners.pet_statuses.'.$status->value)),
            'reminders' => $cancelled['reminders'],
            'appointments' => $cancelled['appointments'],
        ]));
    }

    // --- Weights -----------------------------------------------------------------

    public function openWeights(string $petId, AccessLogger $accessLog): void
    {
        $pet = $this->findPet($petId);
        $this->authorize('view', $pet);
        $this->activePetId = $pet->id;
        $this->weightKg = '';
        $this->weightDate = now()->toDateString();
        $this->resetValidation();
        unset($this->weights);
        $accessLog->log(AccessAction::VIEW, $pet, ownerId: $this->ownerId, details: ['section' => 'weights']);
        Flux::modal('weights')->show();
    }

    public function addWeight(AccessLogger $accessLog): void
    {
        $pet = $this->findPet((string) $this->activePetId);
        $this->authorize('update', $pet);
        $this->validate([
            'weightKg' => ['required', 'numeric', 'gt:0', 'max:1500'],
            'weightDate' => ['required', 'date', 'before_or_equal:today'],
        ], [], ['weightKg' => mb_strtolower(__('owners.weight.kg')), 'weightDate' => mb_strtolower(__('owners.weight.date'))]);

        $date = CarbonImmutable::parse($this->weightDate);
        $record = WeightRecord::query()->create([
            'pet_id' => $pet->id,
            'weight_kg' => round((float) $this->weightKg, 3),
            'recorded_at' => $date->isToday() ? now() : $date->setTime(12, 0),
            'recorded_by_id' => auth()->id(),
        ]);
        $accessLog->log(AccessAction::CREATE, $record, ownerId: $this->ownerId, details: ['pet_id' => $pet->id]);

        $this->weightKg = '';
        unset($this->weights, $this->owner);
        Flux::toast(text: __('owners.weight.saved'), variant: 'success');
    }

    /**
     * Every entry for the chosen pet(s) and dates, all types; the tabs count from this.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function timelineAll(): \Illuminate\Support\Collection
    {
        $from = $this->recordsFrom !== '' ? $this->parseDate($this->recordsFrom) : null;
        $to = $this->recordsTo !== '' ? $this->parseDate($this->recordsTo) : null;

        if ($this->recordsPetId === 'all') {
            return app(PetTimeline::class)->forPets($this->owner->pets, auth()->user(), null, 100, $from, $to);
        }

        $pet = $this->recordsPet;

        // Name the pet on every entry, also when only one pet is shown.
        return $pet ? app(PetTimeline::class)->for($pet, auth()->user(), null, 100, $from, $to)->map(fn (array $e) => $e + ['pet' => $pet->name]) : collect();
    }

    /** @return \Illuminate\Support\Collection<int, array<string, mixed>> */
    #[Computed]
    public function timeline(): \Illuminate\Support\Collection
    {
        $type = $this->recordsType ?: null;

        return $type ? $this->timelineAll->where('type', $type)->values() : $this->timelineAll;
    }

    private function parseDate(string $value): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Pet shown in the profile window. */
    public ?string $profilePetId = null;

    public function openProfile(string $petId, AccessLogger $accessLog): void
    {
        $pet = $this->findPet($petId);
        $this->authorize('pets.view');
        $this->profilePetId = $pet->id;
        unset($this->profilePet);
        $accessLog->log(AccessAction::VIEW, $pet, ownerId: $this->ownerId, details: ['via' => 'pet-profile']);
        Flux::modal('pet-profile')->show();
    }

    /** Switch the records below to this pet and close the window. */
    public function showPetRecords(string $petId): void
    {
        $pet = $this->findPet($petId);
        $this->recordsPetId = $pet->id;
        $this->recordsType = '';
        unset($this->timelineAll, $this->timeline);
        Flux::modal('pet-profile')->close();
        $this->js("document.getElementById('records')?.scrollIntoView({behavior: 'smooth'})");
    }

    #[Computed]
    public function profilePet(): ?Pet
    {
        if (! $this->profilePetId) {
            return null;
        }

        return $this->owner->pets()->with([
            'careRecords' => fn ($q) => $q->with('vaccineProduct')->orderByDesc('given_at')->limit(30),
            'visits' => fn ($q) => $q->with(['vet', 'diagnoses'])->withCount('careRecords')->orderByDesc('started_at')->limit(10),
            'weights' => fn ($q) => $q->orderByDesc('recorded_at')->limit(6),
        ])->find($this->profilePetId);
    }

    public function toggleEntry(string $key): void
    {
        $this->openEntry = $this->openEntry === $key ? null : $key;
    }

    /** The open entry's details, respecting what the role may read (SPEC 4). */
    #[Computed]
    public function openDetail(): ?array
    {
        if (! $this->openEntry || ! str_contains($this->openEntry, ':')) {
            return null;
        }
        [$type, $id] = explode(':', $this->openEntry, 2);
        $petIds = $this->owner->pets->pluck('id')->all();
        $user = auth()->user();

        if ($type === 'visit' && $user->can('visits.view-reason')) {
            $v = App\Models\Visit::query()->with(['diagnoses', 'procedures.serviceType', 'careRecords.vaccineProduct', 'prescriptions.item', 'attachments', 'vet'])->whereIn('pet_id', $petIds)->find($id);
            if (! $v) {
                return null;
            }
            app(AccessLogger::class)->log(AccessAction::VIEW, $v, ownerId: $this->owner->id, details: ['via' => 'owner-page']);
            $full = $user->can('visits.view-notes');

            return ['type' => 'visit', 'visit' => $v, 'full' => $full];
        }

        if ($type === 'lab' && $user->can('labs.view')) {
            $p = App\Models\LabPanel::query()->with(['results', 'template'])->whereIn('pet_id', $petIds)->find($id);
            if (! $p) {
                return null;
            }
            app(AccessLogger::class)->log(AccessAction::VIEW, $p, ownerId: $this->owner->id, details: ['via' => 'owner-page']);

            return ['type' => 'lab', 'panel' => $p];
        }

        return null;
    }

    /** Opens the compare view for a panel's template and pet (SPEC 6.2). */
    public function openCompare(string $panelId): void
    {
        $this->authorize('labs.view');
        $panel = App\Models\LabPanel::query()->whereIn('pet_id', $this->owner->pets->pluck('id'))->findOrFail($panelId);
        $this->compareTemplateId = $panel->template_id.'|'.$panel->pet_id;
        unset($this->comparison);
        Flux::modal('lab-compare')->show();
    }

    /**
     * Same panel over time, oldest to newest: analyte rows against date columns.
     *
     * @return array{panels: \Illuminate\Support\Collection<int, App\Models\LabPanel>, rows: array<string, array<string, mixed>>}|null
     */
    #[Computed]
    public function comparison(): ?array
    {
        if (! $this->compareTemplateId || ! auth()->user()->can('labs.view')) {
            return null;
        }
        [$templateId, $petId] = array_pad(explode('|', $this->compareTemplateId, 2), 2, null);
        $panels = App\Models\LabPanel::query()->with('results')->where('pet_id', $petId)->where('template_id', $templateId)
            ->whereIn('pet_id', $this->owner->pets->pluck('id'))->orderBy('result_date')->limit(12)->get()->toBase();
        if ($panels->count() < 1) {
            return null;
        }
        app(AccessLogger::class)->log(AccessAction::VIEW, $panels->last(), ownerId: $this->owner->id, details: ['via' => 'lab-compare']);

        $rows = [];
        foreach ($panels as $panel) {
            foreach ($panel->results as $r) {
                $rows[$r->test_name]['unit'] = $r->unit;
                $rows[$r->test_name]['low'] = $r->reference_low;
                $rows[$r->test_name]['high'] = $r->reference_high;
                $rows[$r->test_name]['values'][$panel->id] = ['value' => $r->value, 'abnormal' => $r->abnormal];
            }
        }

        return ['panels' => $panels, 'rows' => $rows];
    }

    /** Admin only: who opened this owner's records (SPEC 6.2). */
    #[Computed]
    public function recentAccess(): \Illuminate\Support\Collection
    {
        if (! auth()->user()->can('access-log.view')) {
            return collect();
        }

        return App\Models\AccessLog::query()->with('user:id,name')->where('owner_id', $this->owner->id)
            ->orderByDesc('seq')->limit(15)->get()->toBase();
    }

    /** Take payment: opens the oldest invoice with a balance (SPEC 6.2). */
    public function takePayment(): void
    {
        $this->authorize('billing.take-payment');
        $invoice = $this->owner->invoices()
            ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::PARTLY_PAID])
            ->orderBy('issued_at')->first();

        if (! $invoice) {
            Flux::toast(__('billing.nothing_owed'));

            return;
        }
        $this->redirectRoute('invoices.show', $invoice, navigate: true);
    }

    #[Computed]
    public function recordsPet(): ?Pet
    {
        $pets = $this->owner->pets;

        return $pets->firstWhere('id', $this->recordsPetId) ?? $pets->first(fn (Pet $p) => $p->isActive()) ?? $pets->first();
    }

    /** "New visit": with one active pet start straight away, with more ask which pet is being seen. */
    public function chooseVisitPet(VisitRecorder $visits): void
    {
        $this->authorize('create', App\Models\Visit::class);
        $active = $this->owner->pets->filter(fn (Pet $p) => $p->isActive());
        abort_if($active->isEmpty(), 422);

        if ($active->count() === 1) {
            $this->startVisit((string) $active->first()->id, $visits);

            return;
        }
        Flux::modal('visit-pet')->show();
    }

    public function startVisit(string $petId, VisitRecorder $visits): void
    {
        $this->authorize('create', App\Models\Visit::class);
        $pet = $this->findPet($petId);
        abort_unless($pet->isActive(), 422);

        $visit = $visits->start($pet, auth()->user());
        $this->redirectRoute('visits.show', $visit, navigate: true);
    }

    public function openUpload(): void
    {
        $this->authorize('create', Attachment::class);
        $this->reset(['upload', 'uploadTitle']);
        $this->uploadPetId = $this->recordsPet?->id;
        $this->uploadType = 'LAB_REPORT';
        $this->uploadDate = today()->toDateString();
        $this->resetValidation();
        Flux::modal('owner-upload')->show();
    }

    public function saveUpload(Attachments $attachments): void
    {
        $this->authorize('create', Attachment::class);
        $this->validate([
            'upload' => ['required', 'file', 'max:'.Attachments::MAX_KB, 'mimes:pdf,jpg,jpeg,png,heic'],
            'uploadPetId' => ['nullable', Rule::in($this->owner->pets->pluck('id')->all())],
            'uploadType' => ['required', Rule::enum(AttachmentType::class)],
            'uploadTitle' => ['required', 'string', 'max:255'],
            'uploadDate' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ], [], [
            'upload' => mb_strtolower(__('records.upload.file')),
            'uploadTitle' => mb_strtolower(__('records.upload.doc_title')),
            'uploadDate' => mb_strtolower(__('records.upload.document_date')),
        ]);

        try {
            $attachments->upload($this->upload, $this->owner, $this->uploadPetId ? $this->findPet($this->uploadPetId) : null,
                AttachmentType::from($this->uploadType), $this->uploadTitle, CarbonImmutable::parse($this->uploadDate));
        } catch (InvalidArgumentException $e) {
            $this->addError('upload', $e->getMessage());

            return;
        }

        $this->reset(['upload', 'uploadTitle']);
        Flux::modal('owner-upload')->close();
        Flux::toast(text: __('records.upload.saved'), variant: 'success');
        unset($this->timeline, $this->timelineAll);
    }

    private function findPet(string $petId): Pet
    {
        return Pet::query()->where('owner_id', $this->ownerId)->findOrFail($petId);
    }
}; ?>

@php
    $owner = $this->owner;
    $dataConsent = $owner->consentFor(App\Enums\ConsentType::DATA_PROCESSING);
    $reminderConsent = $owner->consentFor(App\Enums\ConsentType::REMINDERS);
@endphp

<section class="w-full space-y-6">
    <x-back-link :href="route('owners.index')" :to="__('vet.nav.owners')" class="-mb-3" />
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
    @endif

    {{-- Header ------------------------------------------------------------------}}
    <div class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0 space-y-1">
                <flux:heading size="xl" level="1" data-test="owner-name">{{ $owner->full_name }}</flux:heading>
                <div class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-zinc-600 dark:text-zinc-300">
                    @if ($owner->mobile)
                        <a href="tel:{{ $owner->mobile }}" class="inline-flex items-center gap-1 hover:underline"><flux:icon.phone variant="micro" /> {{ $owner->mobileDisplay() }}</a>
                    @endif
                    @if ($owner->email)
                        <a href="mailto:{{ $owner->email }}" class="inline-flex items-center gap-1 hover:underline"><flux:icon.envelope variant="micro" /> {{ $owner->email }}</a>
                    @endif
                    @if ($owner->address)
                        <span class="inline-flex items-center gap-1"><flux:icon.map-pin variant="micro" /> {{ $owner->address }}</span>
                    @endif
                </div>
                <div class="flex flex-wrap items-center gap-2 pt-1 text-sm">
                    <flux:badge size="sm" icon="chat-bubble-left">{{ __('owners.channels.'.$owner->preferred_channel->value) }}</flux:badge>
                    @if ($reminderConsent?->given)
                        <flux:badge size="sm" color="green" icon="bell">{{ __('owners.consent.reminders_on') }}</flux:badge>
                    @else
                        <flux:badge size="sm" color="amber" icon="bell-slash">{{ __('owners.consent.reminders_off') }}</flux:badge>
                    @endif
                    @unless ($dataConsent?->given)
                        <flux:badge size="sm" color="red">{{ __('owners.consent.data_missing') }}</flux:badge>
                    @endunless
                    @if ($owner->legacy_id)
                        <flux:badge size="sm" color="zinc">{{ __('owners.profile.imported') }}</flux:badge>
                    @endif
                    @if ($this->noShows > 0)
                        <flux:badge size="sm" color="orange">{{ trans_choice('owners.profile.no_shows', $this->noShows, ['count' => $this->noShows]) }}</flux:badge>
                    @endif
                </div>
                @if ($owner->secondary_contact_name || $owner->secondary_contact_mobile)
                    <flux:text class="pt-1 text-sm">{{ __('owners.profile.second_contact') }}: {{ $owner->secondary_contact_name }} {{ App\Support\PhoneNumber::display($owner->secondary_contact_mobile) }}</flux:text>
                @endif
                @if ($owner->notes)
                    <flux:text class="pt-1 text-sm italic">{{ $owner->notes }}</flux:text>
                @endif
            </div>

            <div class="text-right">
                <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('owners.profile.balance') }}</div>
                <div @class(['text-2xl font-semibold tabular-nums', 'text-red-600' => $this->balance > 0, 'text-zinc-500' => $this->balance === 0]) data-test="owner-balance">
                    ₱{{ number_format($this->balance / 100, 2) }}
                </div>
            </div>
        </div>

        <div class="mt-4 flex flex-wrap gap-2 border-t border-zinc-100 pt-4 dark:border-zinc-800">
            @can('update', $owner)
                <flux:button size="sm" icon="pencil-square" wire:click="editOwner">{{ __('owners.profile.edit') }}</flux:button>
                <flux:button size="sm" icon="shield-check" wire:click="editConsent">{{ __('owners.consent.update') }}</flux:button>
                @if (config('vet.owner_portal'))
                    <flux:button size="sm" icon="device-phone-mobile" wire:click="togglePortal">{{ $owner->portal_enabled_at ? __('portal.staff.disable') : __('portal.staff.enable') }}</flux:button>
                @endif
            @endcan
            @can('create', App\Models\Pet::class)
                <flux:button size="sm" icon="plus" wire:click="addPet" data-test="add-pet">{{ __('owners.profile.add_pet') }}</flux:button>
            @endcan
            <flux:separator vertical class="mx-1" />
            @if (auth()->user()->can('appointments.manage-all') || auth()->user()->can('appointments.manage-own'))
                <flux:button size="sm" icon="calendar" :href="route('calendar', ['owner' => $ownerId])" wire:navigate>{{ __('owners.profile.new_appointment') }}</flux:button>
            @endif
            @if ($this->owner->pets->contains(fn ($p) => $p->isActive()))
                @can('create', App\Models\Visit::class)
                    <flux:button size="sm" icon="clipboard-document-list" wire:click="chooseVisitPet" data-test="new-visit">{{ __('owners.profile.new_visit') }}</flux:button>
                @endcan
            @endif
            @can('billing.take-payment')
                <flux:button size="sm" icon="banknotes" wire:click="takePayment" :disabled="$this->balance <= 0" data-test="take-payment">{{ __('owners.profile.take_payment') }}</flux:button>
            @endcan
            @can('create', App\Models\Attachment::class)
                <flux:button size="sm" icon="arrow-up-tray" wire:click="openUpload">{{ __('owners.profile.upload_pdf') }}</flux:button>
            @endcan
        </div>
    </div>

    {{-- Pet cards -------------------------------------------------------------}}
    <div>
        <flux:heading size="lg" class="mb-3">{{ __('owners.profile.pets') }}</flux:heading>

        @if ($owner->pets->isEmpty())
            <flux:callout icon="information-circle" variant="secondary" :text="__('owners.profile.no_pets')" />
        @endif

        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($owner->pets as $pet)
                @php $care = $this->careStatus($pet); @endphp
                <article wire:key="pet-{{ $pet->id }}" data-test="pet-card"
                    @class(['flex flex-col rounded-xl border border-zinc-200 p-4 transition hover:border-zinc-300 hover:shadow-sm dark:border-zinc-700', 'opacity-60 grayscale' => ! $pet->isActive()])>
                    <div class="-m-1.5 flex cursor-pointer gap-3 rounded-lg p-1.5 hover:bg-zinc-50 focus-visible:outline-2 focus-visible:outline-zinc-400 dark:hover:bg-zinc-800/60"
                         role="button" tabindex="0" wire:click="openProfile('{{ $pet->id }}')" x-on:keydown.enter="$wire.openProfile('{{ $pet->id }}')"
                         title="{{ __('owners.profile_modal.open') }}" data-test="open-pet-profile">
                        @if ($url = $this->photoUrl($pet))
                            <img src="{{ $url }}" alt="{{ $pet->name }}" class="size-16 shrink-0 rounded-lg object-cover" loading="lazy">
                        @else
                            <div class="flex size-16 shrink-0 items-center justify-center rounded-lg bg-zinc-100 text-xl font-semibold text-zinc-500 dark:bg-zinc-800">{{ mb_substr($pet->name, 0, 1) }}</div>
                        @endif
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <flux:heading size="lg">{{ $pet->name }}</flux:heading>
                                <span class="text-xs font-medium text-sky-700 dark:text-sky-400">{{ __('owners.profile_modal.open') }} →</span>
                                @unless ($pet->isActive())
                                    <flux:badge size="sm" color="zinc">{{ __('owners.pet_statuses.'.$pet->status->value) }} {{ $pet->status_date?->format('j M Y') }}</flux:badge>
                                @endunless
                            </div>
                            <div class="text-sm text-zinc-600 dark:text-zinc-300">
                                {{ $pet->speciesLabel() }}@if ($pet->breed) · {{ $pet->breed }}@endif
                                · {{ __('owners.sexes.'.$pet->sex->value) }}@if ($pet->neutered) ({{ mb_strtolower(__('owners.pet.neutered')) }})@endif
                            </div>
                            <div class="text-sm text-zinc-600 dark:text-zinc-300">
                                {{ $pet->ageLabel() ?? __('owners.pet.unknown_age') }}
                                ·
                                @if ($pet->latestWeight)
                                    {{ __('owners.weight.value', ['kg' => rtrim(rtrim(number_format((float) $pet->latestWeight->weight_kg, 2), '0'), '.')]) }}
                                    <span class="text-xs text-zinc-500">({{ $pet->latestWeight->recorded_at->format('j M Y') }})</span>
                                @else
                                    {{ __('owners.pet.no_weight') }}
                                @endif
                            </div>
                            @if ($pet->microchip_number)
                                <div class="text-xs text-zinc-500">{{ __('owners.pet.microchip') }}: {{ $pet->microchip_number }}</div>
                            @endif
                        </div>
                    </div>

                    @if ($pet->alerts || $pet->allergies)
                        <div class="mt-3 space-y-1 rounded-lg border border-red-200 bg-red-50 p-2 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200" role="alert" data-test="pet-alerts">
                            @if ($pet->alerts)<div><strong>{{ __('owners.pet.alert') }}:</strong> {{ $pet->alerts }}</div>@endif
                            @if ($pet->allergies)<div><strong>{{ __('owners.pet.allergy') }}:</strong> {{ $pet->allergies }}</div>@endif
                        </div>
                    @endif

                    <div class="mt-3 flex flex-wrap items-center gap-2 text-sm">
                        <span class="text-zinc-500">{{ __('owners.pet.vaccine_status') }}:</span>
                        <flux:badge size="sm" :color="$care->badgeColor()" data-test="vaccine-status">{{ __('owners.vaccine.'.$care->vaccineStatus) }}</flux:badge>
                    </div>
                    <div class="mt-1 text-sm">
                        <span class="text-zinc-500">{{ __('owners.pet.next_due') }}:</span>
                        @if ($care->nextDueDate)
                            <span @class(['font-medium', 'text-red-600' => $care->anyOverdue])>{{ $care->nextDueName }} · {{ $care->nextDueDate->format('j M Y') }}</span>
                        @else
                            {{ __('owners.pet.nothing_due') }}
                        @endif
                    </div>

                    <div class="mt-auto flex flex-wrap gap-2 pt-4">
                        @if ($pet->isActive())
                            @can('create', App\Models\Visit::class)
                                <flux:button size="xs" variant="primary" icon="clipboard-document-list" wire:click="startVisit('{{ $pet->id }}')">{{ __('owners.profile.start_visit') }}</flux:button>
                            @endcan
                        @endif
                        <flux:button size="xs" icon="scale" wire:click="openWeights('{{ $pet->id }}')">{{ __('owners.weight.history') }}</flux:button>
                        @can('update', $pet)
                            <flux:button size="xs" icon="pencil-square" wire:click="editPet('{{ $pet->id }}')">{{ __('owners.pet.edit') }}</flux:button>
                            <flux:button size="xs" icon="arrow-path" wire:click="openStatus('{{ $pet->id }}')">{{ __('owners.pet_status.change') }}</flux:button>
                        @endcan
                    </div>
                </article>
            @endforeach
        </div>
    </div>

    {{-- Medical records (SPEC 6.3) ---------------------------------------------------}}
    @if ($owner->pets->isNotEmpty())
        @can('create', App\Models\Attachment::class)
        <div class="space-y-3" id="records" x-data="{ over: false }"
            x-on:dragover.prevent="over = true" x-on:dragleave.prevent="over = false"
            x-on:drop.prevent="over = false; if ($event.dataTransfer.files.length) { $wire.openUpload().then(() => $wire.upload('upload', $event.dataTransfer.files[0])) }"
            :class="over && 'rounded-xl outline-2 outline-dashed outline-teal-500'">
        @else
        <div class="space-y-3" id="records">
        @endcan
            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:heading size="lg">{{ __('records.medical_records') }}</flux:heading>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($owner->pets->count() > 1)
                        <flux:select size="sm" wire:model.live="recordsPetId" class="w-44" :aria-label="__('records.upload.pet')">
                            <flux:select.option value="all" :selected="$recordsPetId === 'all'">{{ __('records.all_pets') }}</flux:select.option>
                            @foreach ($owner->pets as $pet)
                                <flux:select.option :value="$pet->id" :selected="$recordsPetId !== 'all' && $this->recordsPet?->id === $pet->id">{{ $pet->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif

                    <div class="w-36"><flux:input size="sm" type="date" wire:model.live="recordsFrom" :aria-label="__('records.from')" /></div>
                    <div class="w-36"><flux:input size="sm" type="date" wire:model.live="recordsTo" :aria-label="__('records.to')" /></div>
                </div>
            </div>
            @php
                $tlCounts = $this->timelineAll->countBy('type');
                $tlIcons = ['visit' => 'clipboard-document-list', 'care' => 'shield-check', 'prescription' => 'beaker', 'lab' => 'chart-bar', 'file' => 'document-text'];
                $tlTones = ['visit' => 'bg-sky-50 text-sky-600 dark:bg-sky-500/10', 'care' => 'bg-green-50 text-green-600 dark:bg-green-500/10', 'prescription' => 'bg-blue-50 text-blue-600 dark:bg-blue-500/10', 'lab' => 'bg-violet-50 text-violet-600 dark:bg-violet-500/10', 'file' => 'bg-zinc-100 text-zinc-600 dark:bg-zinc-800'];
                $tlGroups = $this->timeline->groupBy('type');
                $tlOrdered = collect(App\Services\Pets\PetTimeline::TYPES)->flatMap(fn ($t) => $tlGroups->get($t, collect()))->values();
            @endphp
            <div class="flex flex-wrap gap-1.5" role="tablist" data-test="record-tabs">
                @foreach (array_merge([''], App\Services\Pets\PetTimeline::TYPES) as $tab)
                    @php $tabOn = $recordsType === $tab; $tabCount = $tab === '' ? $this->timelineAll->count() : ($tlCounts[$tab] ?? 0); @endphp
                    <button type="button" role="tab" aria-selected="{{ $tabOn ? 'true' : 'false' }}" wire:click="$set('recordsType', '{{ $tab }}')"
                        class="inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-sm transition {{ $tabOn ? 'border-zinc-800 bg-zinc-800 text-white dark:border-white dark:bg-white dark:text-zinc-900' : 'border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300' }} {{ $tab !== '' && ! $tabCount ? 'opacity-50' : '' }}">
                        @if ($tab !== '')<flux:icon :name="$tlIcons[$tab]" variant="micro" />@endif
                        {{ $tab === '' ? __('records.all') : __('records.types.'.$tab) }}
                        <span class="rounded-full px-1.5 text-xs tabular-nums {{ $tabOn ? 'bg-white/20' : 'bg-zinc-100 dark:bg-zinc-800' }}">{{ $tabCount }}</span>
                    </button>
                @endforeach
            </div>
            <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                @forelse ($tlOrdered as $entry)
                    @php $href = $entry['href']; @endphp
                    @if ($loop->first || $tlOrdered[$loop->index - 1]['type'] !== $entry['type'])
                        <div class="flex items-center gap-2.5 border-zinc-200 bg-zinc-50 px-4 py-2 dark:border-zinc-700 dark:bg-zinc-800/60 {{ $loop->first ? '' : 'border-t' }}" data-test="record-group">
                            <span class="flex size-7 items-center justify-center rounded-md {{ $tlTones[$entry['type']] }}"><flux:icon :name="$tlIcons[$entry['type']]" variant="micro" /></span>
                            <span class="text-sm font-semibold text-zinc-800 dark:text-zinc-100">{{ __('records.types.'.$entry['type']) }}</span>
                            <span class="text-xs text-zinc-500">{{ $tlGroups->get($entry['type'])->count() }}</span>
                        </div>
                    @endif
                    <div wire:key="tl-{{ $entry['type'] }}-{{ $entry['id'] }}" class="flex items-center gap-3 border-t border-zinc-100 px-4 py-3 dark:border-zinc-800">
                        <div class="w-24 shrink-0 text-sm text-zinc-500">{{ $entry['date']->format('j M Y') }}</div>
                        <div class="min-w-0 flex-1">
                            @if (isset($entry['pet']))
                                <span class="me-1.5 inline-flex items-center gap-1 rounded-md bg-sky-50 px-1.5 py-0.5 align-middle text-xs font-semibold text-sky-800 dark:bg-sky-950 dark:text-sky-200" data-test="entry-pet"><flux:icon.heart variant="micro" class="size-3" />{{ $entry['pet'] }}</span>
                            @endif
                            @if ($href)
                                <a href="{{ $href }}" wire:navigate class="font-medium hover:underline">{{ $entry['title'] }}</a>
                            @else
                                <span class="font-medium">{{ $entry['title'] }}</span>
                            @endif
                            @if ($entry['detail'])
                                <flux:text size="sm" class="truncate">{{ $entry['detail'] }}</flux:text>
                            @endif
                        </div>
                        @if ($entry['badge'])
                            <flux:badge size="sm" :color="$entry['badgeColor']">{{ $entry['badge'] }}</flux:badge>
                        @endif
                        @if ($entry['type'] === 'visit' || $entry['model'] instanceof App\Models\LabPanel)
                            <flux:button size="xs" variant="ghost" :icon="$openEntry === $entry['type'].':'.$entry['id'] ? 'chevron-up' : 'chevron-down'" wire:click="toggleEntry('{{ $entry['type'] }}:{{ $entry['id'] }}')" :aria-label="__('records.expand')" />
                        @endif
                    </div>
                    @if ($openEntry === $entry['type'].':'.$entry['id'] && ($detail = $this->openDetail))
                        <div class="bg-zinc-50 px-4 py-3 text-sm dark:bg-zinc-800/40" wire:key="tl-open-{{ $entry['id'] }}" data-test="entry-detail">
                            @if ($detail['type'] === 'visit')
                                @php $v = $detail['visit']; @endphp
                                @if ($v->reason)
                                    <p class="mb-2"><span class="font-medium">{{ __('records.fields.reason') }}:</span> {{ $v->reason }}</p>
                                @endif
                                @if ($detail['full'])
                                    <dl class="grid gap-x-4 gap-y-1 sm:grid-cols-[8rem_1fr]">
                                        @if ($v->diagnoses->isNotEmpty()) <dt class="font-medium">{{ __('records.diagnoses') }}</dt><dd>{{ $v->diagnoses->pluck('text')->implode(', ') }}</dd> @endif
                                        @foreach (['subjective' => 'S', 'objective' => 'O', 'assessment' => 'A', 'plan' => 'P'] as $col => $letter)
                                            @if ($v->{$col}) <dt class="font-medium">{{ __('records.fields.'.$col) }}</dt><dd class="whitespace-pre-line">{{ $v->{$col} }}</dd> @endif
                                        @endforeach
                                        @if ($v->weight_kg) <dt class="font-medium">{{ __('records.fields.weight_kg') }}</dt><dd>{{ rtrim(rtrim((string) $v->weight_kg, '0'), '.') }} kg</dd> @endif
                                        @if ($v->temperature_c) <dt class="font-medium">{{ __('records.fields.temperature_c') }}</dt><dd>{{ $v->temperature_c }} °C</dd> @endif
                                        @if ($v->procedures->isNotEmpty()) <dt class="font-medium">{{ __('records.procedures') }}</dt><dd>{{ $v->procedures->map(fn ($p) => $p->serviceType->name)->implode(', ') }}</dd> @endif
                                        @if ($v->prescriptions->isNotEmpty()) <dt class="font-medium">{{ __('records.visit_summary.prescriptions') }}</dt><dd>{{ $v->prescriptions->map(fn ($rx) => $rx->item->name)->implode(', ') }}</dd> @endif
                                    </dl>
                                @else
                                    <flux:text size="sm">{{ __('records.reason_only') }}</flux:text>
                                @endif
                                @if ($v->careRecords->isNotEmpty())
                                    <dl class="mt-1 grid gap-x-4 gap-y-1 sm:grid-cols-[8rem_1fr]" data-test="entry-care">
                                        <dt class="font-medium">{{ __('records.visit_summary.care') }}</dt>
                                        <dd>{{ $v->careRecords->map(fn ($c) => ($c->vaccineProduct->name ?? __('records.care_kind.'.$c->kind->value)).($c->next_due_date ? ' ('.__('records.visit_summary.next_due', ['date' => $c->next_due_date->format('j M Y')]).')' : ''))->implode(', ') }}</dd>
                                    </dl>
                                @endif
                                @if ($v->attachments->isNotEmpty())
                                    <dl class="mt-1 grid gap-x-4 gap-y-1 sm:grid-cols-[8rem_1fr]">
                                        <dt class="font-medium">{{ __('records.visit_summary.files') }}</dt>
                                        <dd>{{ $v->attachments->pluck('title')->implode(', ') }}</dd>
                                    </dl>
                                @endif
                                @if (! $v->reason && $v->careRecords->isEmpty() && $v->diagnoses->isEmpty() && $v->procedures->isEmpty() && $v->prescriptions->isEmpty() && $v->attachments->isEmpty() && ! $v->subjective && ! $v->objective && ! $v->assessment && ! $v->plan && ! $v->weight_kg)
                                    <flux:text size="sm" class="text-zinc-500">{{ __('records.visit_summary.empty') }}</flux:text>
                                @endif
                                @can('viewReason', $v)
                                    <flux:button size="xs" class="mt-3" icon="arrow-top-right-on-square" :href="route('visits.show', $v)" wire:navigate>{{ __('records.open_visit') }}</flux:button>
                                @endcan
                            @else
                                @php $p = $detail['panel']; @endphp
                                <table class="w-full text-xs">
                                    <thead class="text-zinc-500"><tr><th class="text-start">{{ __('records.labs.test') }}</th><th class="text-end">{{ __('records.labs.value') }}</th><th class="px-2 text-start">{{ __('records.labs.unit') }}</th><th class="text-end">{{ __('records.labs.range') }}</th></tr></thead>
                                    <tbody>
                                        @foreach ($p->results as $r)
                                            @php $bad = in_array($r->abnormal, [App\Enums\AbnormalFlag::LOW, App\Enums\AbnormalFlag::HIGH], true); @endphp
                                            <tr class="{{ $bad ? 'font-semibold text-red-600' : '' }}">
                                                <td>{{ $r->test_name }}</td><td class="text-end tabular-nums">{{ $r->value }}{{ $bad ? ($r->abnormal === App\Enums\AbnormalFlag::HIGH ? ' ↑' : ' ↓') : '' }}</td>
                                                <td class="px-2">{{ $r->unit }}</td>
                                                <td class="text-end tabular-nums">{{ $r->reference_low !== null || $r->reference_high !== null ? rtrim(rtrim((string) $r->reference_low, '0'), '.').' – '.rtrim(rtrim((string) $r->reference_high, '0'), '.') : '' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                                @if ($p->template_id)
                                    <flux:button size="xs" class="mt-2" icon="chart-bar" wire:click="openCompare('{{ $p->id }}')">{{ __('records.compare') }}</flux:button>
                                @endif
                            @endif
                        </div>
                    @endif
                @empty
                    <div class="px-4 py-6 text-center text-sm text-zinc-400">{{ __('records.empty') }}</div>
                @endforelse
            </div>
        </div>
    @endif

    {{-- Billing (SPEC 6.2, 6.7) --}}
    @can('billing.view')
        @php $invoices = $this->invoices; @endphp
        @php $live = $invoices->where('status', '!=', InvoiceStatus::VOID)->where('status', '!=', InvoiceStatus::DRAFT); @endphp
        <div class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900" data-test="owner-billing">
            <div class="flex items-center justify-between border-b border-zinc-200 px-4 py-3 dark:border-zinc-700">
                <flux:heading size="lg">{{ __('billing.owner_section') }}</flux:heading>
                <flux:text size="sm">{{ __('billing.owner_totals', [
                    'charged' => \App\Services\Billing\Money::format((int) $live->sum('total')),
                    'paid' => \App\Services\Billing\Money::format((int) $live->sum('amount_paid')),
                    'balance' => \App\Services\Billing\Money::format((int) $live->sum('balance')),
                ]) }}</flux:text>
            </div>
            <table class="w-full text-sm">
                <thead class="text-xs text-zinc-500">
                    <tr>
                        <th class="px-4 py-2 text-start">{{ __('billing.date') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('billing.number') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('billing.pet') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('billing.total') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('billing.paid') }}</th>
                        <th class="px-4 py-2 text-end">{{ __('billing.balance') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('billing.status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($invoices as $inv)
                        <tr wire:key="oinv-{{ $inv->id }}" class="cursor-pointer hover:bg-zinc-50 dark:hover:bg-zinc-800/50 {{ $inv->status === InvoiceStatus::VOID ? 'text-zinc-400 line-through' : '' }}" wire:click="toggleInvoice('{{ $inv->id }}')">
                            <td class="px-4 py-2 whitespace-nowrap">{{ ($inv->issued_at ?? $inv->getAttribute('created_at'))?->format('j M Y') }}</td>
                            <td class="px-4 py-2">{{ $inv->number ?? __('billing.draft') }} @if ($inv->imported) <flux:badge size="sm" color="zinc">{{ __('billing.imported') }}</flux:badge> @endif</td>
                            <td class="px-4 py-2">{{ $inv->pet->name ?? '—' }}</td>
                            <td class="px-4 py-2 text-end tabular-nums">{{ \App\Services\Billing\Money::format($inv->total) }}</td>
                            <td class="px-4 py-2 text-end tabular-nums">{{ \App\Services\Billing\Money::format($inv->amount_paid) }}</td>
                            <td class="px-4 py-2 text-end tabular-nums {{ $inv->balance > 0 ? 'text-red-600' : '' }}">{{ \App\Services\Billing\Money::format($inv->balance) }}</td>
                            <td class="px-4 py-2"><flux:badge size="sm" :color="match ($inv->status) { InvoiceStatus::PAID => 'green', InvoiceStatus::VOID => 'red', InvoiceStatus::DRAFT => 'zinc', InvoiceStatus::PARTLY_PAID => 'amber', default => 'orange' }">{{ __('billing.statuses.'.$inv->status->value) }}</flux:badge></td>
                        </tr>
                        @if ($openInvoiceId === $inv->id)
                            <tr wire:key="oinv-open-{{ $inv->id }}">
                                <td colspan="7" class="bg-zinc-50 px-4 py-3 dark:bg-zinc-800/40">
                                    <table class="mb-3 w-full text-xs">
                                        @foreach ($inv->lines as $l)
                                            <tr><td class="py-0.5">{{ $l->description }}</td><td class="py-0.5 text-end">{{ \App\Services\Inventory\Stock::fmt((string) $l->quantity) }} × {{ \App\Services\Billing\Money::format($l->unit_price) }}</td><td class="py-0.5 text-end">{{ \App\Services\Billing\Money::format($l->line_total) }}</td></tr>
                                        @endforeach
                                    </table>
                                    @foreach ($inv->payments as $p)
                                        <div class="flex flex-wrap items-center justify-between gap-2 py-1 text-xs" wire:key="opay-{{ $p->id }}">
                                            <span>{{ $p->paid_at->format('j M Y H:i') }} · {{ \App\Services\Billing\Money::format($p->amount) }} · {{ __('billing.methods.'.$p->method->value) }}{{ $p->refunds->sum('amount') ? ' · '.__('billing.refunds').' -'.\App\Services\Billing\Money::format((int) $p->refunds->sum('amount')) : '' }}</span>
                                            <span class="flex gap-1">
                                                <flux:button size="xs" variant="ghost" icon="printer" :href="route('payments.receipt', $p)" target="_blank">{{ __('billing.print_receipt') }}</flux:button>
                                                <flux:button size="xs" variant="ghost" icon="envelope" wire:click.stop="emailBillingDocument('receipt', '{{ $p->id }}')">{{ __('billing.email_receipt') }}</flux:button>
                                            </span>
                                        </div>
                                    @endforeach
                                    <div class="mt-2 flex gap-2">
                                        <flux:button size="xs" icon="arrow-top-right-on-square" :href="route('invoices.show', $inv)" wire:navigate>{{ __('billing.open') }}</flux:button>
                                        @if ($inv->number)
                                            <flux:button size="xs" icon="printer" :href="route('invoices.pdf', $inv)" target="_blank">{{ __('billing.print_invoice') }}</flux:button>
                                            <flux:button size="xs" icon="envelope" wire:click.stop="emailBillingDocument('invoice', '{{ $inv->id }}')">{{ __('billing.email_receipt') }}</flux:button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="7" class="px-4 py-6 text-center text-zinc-400">{{ __('billing.empty') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endcan

    @can('access-log.view')
        <div class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900" data-test="recent-access">
            <div class="border-b border-zinc-200 px-4 py-3 dark:border-zinc-700"><flux:heading size="lg">{{ __('records.recent_access') }}</flux:heading></div>
            <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                @forelse ($this->recentAccess as $log)
                    <li class="flex flex-wrap justify-between gap-2 px-4 py-2" wire:key="ra-{{ $log->id }}">
                        <span>{{ $log->user->name ?? __('records.system') }} <span class="text-zinc-500">· {{ $log->action->value }} {{ class_basename((string) $log->entity_type) }}</span></span>
                        <span class="text-zinc-500">{{ $log->at->format('j M Y H:i') }}</span>
                    </li>
                @empty
                    <li class="px-4 py-3 text-zinc-400">—</li>
                @endforelse
            </ul>
        </div>
    @endcan

    <flux:modal name="lab-compare" class="w-full max-w-4xl">
        @php $cmp = $this->comparison; @endphp
        <div class="space-y-3">
            <flux:heading size="lg">{{ __('records.compare') }}</flux:heading>
            @if ($cmp)
                <div class="overflow-x-auto">
                    <table class="w-full text-sm" data-test="lab-compare">
                        <thead class="text-xs text-zinc-500">
                            <tr>
                                <th class="px-2 py-1 text-start">{{ __('records.labs.test') }}</th>
                                @foreach ($cmp['panels'] as $panel)<th class="px-2 py-1 text-end">{{ $panel->result_date->format('j M Y') }}</th>@endforeach
                                <th class="px-2 py-1 text-end">{{ __('records.labs.range') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @foreach ($cmp['rows'] as $name => $row)
                                <tr>
                                    <td class="px-2 py-1">{{ $name }} <span class="text-xs text-zinc-400">{{ $row['unit'] ?? '' }}</span></td>
                                    @foreach ($cmp['panels'] as $panel)
                                        @php $cell = $row['values'][$panel->id] ?? null; @endphp
                                        @php $bad = $cell && in_array($cell['abnormal'], [App\Enums\AbnormalFlag::LOW, App\Enums\AbnormalFlag::HIGH], true); @endphp
                                        <td class="px-2 py-1 text-end tabular-nums {{ $bad ? 'font-semibold text-red-600' : '' }}">{{ $cell['value'] ?? '—' }}{{ $bad ? ($cell['abnormal'] === App\Enums\AbnormalFlag::HIGH ? ' ↑' : ' ↓') : '' }}</td>
                                    @endforeach
                                    <td class="px-2 py-1 text-end text-xs text-zinc-500 tabular-nums">{{ isset($row['low']) || isset($row['high']) ? rtrim(rtrim((string) ($row['low'] ?? ''), '0'), '.').' – '.rtrim(rtrim((string) ($row['high'] ?? ''), '0'), '.') : '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </flux:modal>

    {{-- Modals ----------------------------------------------------------------------}}
    {{-- Pet profile: everything about one pet at a glance --}}
    <flux:modal name="pet-profile" class="w-full max-w-3xl">
        @if ($pp = $this->profilePet)
            @php
                $ppCare = $this->careStatus($pp);
                $ppUrl = $this->photoUrl($pp);
            @endphp
            <div class="space-y-5" data-test="pet-profile">
                <div class="flex gap-4">
                    @if ($ppUrl)
                        <img src="{{ $ppUrl }}" alt="{{ $pp->name }}" class="size-24 shrink-0 rounded-xl object-cover">
                    @else
                        <div class="flex size-24 shrink-0 items-center justify-center rounded-xl bg-zinc-100 text-3xl font-semibold text-zinc-500 dark:bg-zinc-800">{{ mb_substr($pp->name, 0, 1) }}</div>
                    @endif
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <flux:heading size="xl">{{ $pp->name }}</flux:heading>
                            <flux:badge size="sm" :color="$pp->isActive() ? 'green' : 'zinc'">{{ __('owners.pet_statuses.'.$pp->status->value) }}</flux:badge>
                        </div>
                        <flux:text class="mt-1">{{ $pp->speciesLabel() }}@if ($pp->breed) · {{ $pp->breed }}@endif · {{ __('owners.sexes.'.$pp->sex->value) }}@if ($pp->neutered) ({{ mb_strtolower(__('owners.pet.neutered')) }})@endif</flux:text>
                        <dl class="mt-3 grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
                            <div><dt class="text-xs uppercase tracking-wide text-zinc-500">{{ __('owners.profile_modal.age') }}</dt><dd class="font-medium">{{ $pp->ageLabel() ?? __('owners.pet.unknown_age') }}</dd></div>
                            <div><dt class="text-xs uppercase tracking-wide text-zinc-500">{{ __('owners.pet.date_of_birth') }}</dt><dd class="font-medium">{{ $pp->date_of_birth?->format('j M Y') ?? '—' }}@if ($pp->date_of_birth && $pp->date_of_birth_estimated) <span class="text-xs font-normal text-zinc-500">({{ __('owners.profile_modal.estimated') }})</span>@endif</dd></div>
                            <div><dt class="text-xs uppercase tracking-wide text-zinc-500">{{ __('owners.profile_modal.weight') }}</dt><dd class="font-medium">{{ $pp->latestWeight ? __('owners.weight.value', ['kg' => rtrim(rtrim(number_format((float) $pp->latestWeight->weight_kg, 2), '0'), '.')]) : '—' }}</dd></div>
                            <div><dt class="text-xs uppercase tracking-wide text-zinc-500">{{ __('owners.pet.colour_markings') }}</dt><dd class="font-medium">{{ $pp->colour_markings ?: '—' }}</dd></div>
                            <div class="col-span-2"><dt class="text-xs uppercase tracking-wide text-zinc-500">{{ __('owners.pet.microchip') }}</dt><dd class="font-medium tabular-nums">{{ $pp->microchip_number ?: '—' }}</dd></div>
                        </dl>
                    </div>
                </div>

                @if ($pp->alerts || $pp->allergies)
                    <div class="space-y-1 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200" role="alert">
                        @if ($pp->alerts)<div><strong>{{ __('owners.pet.alert') }}:</strong> {{ $pp->alerts }}</div>@endif
                        @if ($pp->allergies)<div><strong>{{ __('owners.pet.allergy') }}:</strong> {{ $pp->allergies }}</div>@endif
                    </div>
                @endif

                <div class="grid gap-4 md:grid-cols-2">
                    {{-- Vaccines and care --}}
                    <section class="rounded-xl border border-zinc-200 dark:border-zinc-700">
                        <div class="flex items-center justify-between gap-2 border-b border-zinc-100 px-4 py-2.5 dark:border-zinc-800">
                            <flux:heading>{{ __('records.visit_summary.care') }}</flux:heading>
                            <flux:badge size="sm" :color="$ppCare->badgeColor()">{{ __('owners.vaccine.'.$ppCare->vaccineStatus) }}</flux:badge>
                        </div>
                        @if ($ppCare->nextDueDate)
                            <div @class(['px-4 pt-2.5 text-sm', 'text-red-600' => $ppCare->anyOverdue])>{{ __('owners.pet.next_due') }}: <span class="font-medium">{{ $ppCare->nextDueName }} · {{ $ppCare->nextDueDate->format('j M Y') }}</span></div>
                        @endif
                        <ul class="max-h-64 divide-y divide-zinc-100 overflow-y-auto px-4 text-sm dark:divide-zinc-800">
                            @forelse ($pp->careRecords as $c)
                                <li class="flex items-start justify-between gap-3 py-2" wire:key="pp-care-{{ $c->id }}">
                                    <div class="min-w-0">
                                        <div class="font-medium">{{ $c->vaccineProduct->name ?? __('records.care_kind.'.$c->kind->value) }}</div>
                                        <div class="text-xs text-zinc-500">{{ __('records.care_kind.'.$c->kind->value) }}@if ($c->next_due_date) · {{ __('records.visit_summary.next_due', ['date' => $c->next_due_date->format('j M Y')]) }}@endif</div>
                                    </div>
                                    <span class="shrink-0 text-xs tabular-nums text-zinc-500">{{ $c->given_at->format('j M Y') }}</span>
                                </li>
                            @empty
                                <li class="py-3 text-zinc-400">{{ __('owners.vaccine.none') }}</li>
                            @endforelse
                        </ul>
                    </section>

                    {{-- Visits --}}
                    <section class="rounded-xl border border-zinc-200 dark:border-zinc-700">
                        <div class="border-b border-zinc-100 px-4 py-2.5 dark:border-zinc-800"><flux:heading>{{ __('owners.profile_modal.visits') }}</flux:heading></div>
                        <ul class="max-h-72 divide-y divide-zinc-100 overflow-y-auto px-4 text-sm dark:divide-zinc-800">
                            @forelse ($pp->visits as $pv)
                                <li class="py-2" wire:key="pp-visit-{{ $pv->id }}">
                                    <div class="flex items-center justify-between gap-2">
                                        <a href="{{ route('visits.show', $pv) }}" wire:navigate class="font-medium hover:underline">{{ $pv->started_at->format('D j M Y') }}</a>
                                        <flux:badge size="sm" :color="$pv->status->value === 'SIGNED' ? 'green' : 'amber'">{{ __('records.visit_status.'.$pv->status->value) }}</flux:badge>
                                    </div>
                                    <div class="text-xs text-zinc-500">
                                        {{ $pv->vet?->name }}
                                        @can('visits.view-reason')@if ($pv->reason) · {{ $pv->reason }}@endif @endcan
                                        @if ($pv->diagnoses->isNotEmpty() && auth()->user()->can('visits.view-notes')) · {{ $pv->diagnoses->pluck('text')->implode(', ') }}@endif
                                        @if ($pv->care_records_count) · {{ trans_choice('owners.profile_modal.care_count', $pv->care_records_count) }}@endif
                                    </div>
                                </li>
                            @empty
                                <li class="py-3 text-zinc-400">{{ __('owners.profile_modal.no_visits') }}</li>
                            @endforelse
                        </ul>
                    </section>
                </div>

                @if ($pp->weights->isNotEmpty())
                    <section>
                        <flux:heading class="mb-2">{{ __('owners.profile_modal.weights') }}</flux:heading>
                        <div class="flex flex-wrap gap-2">
                            @foreach ($pp->weights as $w)
                                <span class="rounded-lg border border-zinc-200 px-2.5 py-1 text-sm dark:border-zinc-700"><span class="font-medium tabular-nums">{{ rtrim(rtrim(number_format((float) $w->weight_kg, 2), '0'), '.') }} kg</span> <span class="text-xs text-zinc-500">{{ $w->recorded_at->format('j M Y') }}</span></span>
                            @endforeach
                        </div>
                    </section>
                @endif

                <div class="flex flex-wrap items-center justify-end gap-2 border-t border-zinc-100 pt-4 dark:border-zinc-800">
                    <flux:button size="sm" icon="document-text" wire:click="showPetRecords('{{ $pp->id }}')">{{ __('owners.profile_modal.all_records') }}</flux:button>
                    @can('update', $pp)
                        <flux:button size="sm" icon="pencil-square" x-on:click="$flux.modal('pet-profile').close()" wire:click="editPet('{{ $pp->id }}')">{{ __('owners.pet.edit') }}</flux:button>
                    @endcan
                    @if ($pp->isActive())
                        @can('create', App\Models\Visit::class)
                            <flux:button size="sm" variant="primary" icon="clipboard-document-list" wire:click="startVisit('{{ $pp->id }}')">{{ __('owners.profile.start_visit') }}</flux:button>
                        @endcan
                    @endif
                </div>
            </div>
        @endif
    </flux:modal>

    {{-- Which pet is being seen? (owners with more than one pet) --}}
    <flux:modal name="visit-pet" class="w-full max-w-lg">
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">{{ __('owners.profile.which_pet') }}</flux:heading>
                <flux:text size="sm" class="mt-1">{{ __('owners.profile.which_pet_hint') }}</flux:text>
            </div>
            <div class="grid gap-2 sm:grid-cols-2" data-test="visit-pet-choices">
                @foreach ($this->owner->pets->filter(fn ($p) => $p->isActive()) as $p)
                    <button type="button" wire:key="vp-{{ $p->id }}" wire:click="startVisit('{{ $p->id }}')"
                            class="flex items-center gap-3 rounded-xl border border-zinc-200 p-3 text-start transition hover:border-[#c81e24] hover:bg-red-50/40 focus-visible:outline-2 focus-visible:outline-[#c81e24] dark:border-zinc-700 dark:hover:bg-zinc-800">
                        @if ($url = $this->photoUrl($p))
                            <img src="{{ $url }}" alt="" class="size-12 shrink-0 rounded-lg object-cover">
                        @else
                            <span class="flex size-12 shrink-0 items-center justify-center rounded-lg bg-zinc-100 text-lg font-semibold text-zinc-500 dark:bg-zinc-800">{{ mb_strtoupper(mb_substr($p->name, 0, 1)) }}</span>
                        @endif
                        <span class="min-w-0">
                            <span class="block truncate font-semibold text-zinc-900 dark:text-white">{{ $p->name }}</span>
                            <span class="block truncate text-sm text-zinc-500">{{ $p->speciesLabel() }}@if ($p->breed) · {{ $p->breed }}@endif</span>
                            @if ($p->alerts || $p->allergies)
                                <span class="mt-0.5 block truncate text-xs font-medium text-red-700">{{ __('owners.profile.has_alerts') }}</span>
                            @endif
                        </span>
                    </button>
                @endforeach
            </div>
            <div class="flex justify-end">
                <flux:modal.close><flux:button variant="ghost">{{ __('vet.common.cancel') }}</flux:button></flux:modal.close>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="owner-upload" class="w-full max-w-md">
        <form wire:submit="saveUpload" class="space-y-4">
            <flux:heading size="lg">{{ __('records.upload.title') }}</flux:heading>
            <flux:input type="file" wire:model="upload" :label="__('records.upload.file')" accept=".pdf,.jpg,.jpeg,.png,.heic,application/pdf,image/*" />
            <flux:select wire:model="uploadPetId" :label="__('records.upload.pet')">
                <flux:select.option value="">{{ __('records.upload.whole_owner') }}</flux:select.option>
                @foreach ($owner->pets as $pet)
                    <flux:select.option :value="$pet->id">{{ $pet->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <div class="grid grid-cols-2 gap-4">
                <flux:select wire:model="uploadType" :label="__('records.upload.type')">
                    @foreach (AttachmentType::cases() as $type)
                        <flux:select.option :value="$type->value">{{ __('records.attachment_type.'.$type->value) }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input type="date" wire:model="uploadDate" :label="__('records.upload.document_date')" />
            </div>
            <flux:input wire:model="uploadTitle" :label="__('records.upload.doc_title')" />
            <div class="flex justify-end"><flux:button type="submit" variant="primary">{{ __('records.upload.button') }}</flux:button></div>
        </form>
    </flux:modal>
    <flux:modal name="edit-owner" class="w-full max-w-2xl">
        <form wire:submit="saveOwner" class="space-y-6">
            <flux:heading size="lg">{{ __('owners.profile.edit') }}</flux:heading>
            @include('partials.owners.owner-fields')
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('vet.common.cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('vet.common.save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="consent" class="w-full max-w-2xl">
        <form wire:submit="saveConsent" class="space-y-5">
            <flux:heading size="lg">{{ __('owners.consent.update') }}</flux:heading>
            <flux:checkbox wire:model="consentDataProcessing" :label="__('owners.consent.data_processing')" />
            <flux:checkbox wire:model="consentReminders" :label="__('owners.consent.reminders')" />
            <flux:text class="text-xs">{{ __('owners.consent.no_reminders_warning') }}</flux:text>
            <flux:select wire:model="consentMethod" :label="__('owners.consent.method')">
                @foreach (['PAPER_FORM', 'VERBAL'] as $method)
                    <flux:select.option :value="$method">{{ __('owners.consent_methods.'.$method) }}</flux:select.option>
                @endforeach
            </flux:select>

            <div>
                <flux:heading size="sm" class="mb-2">{{ __('owners.consent.history') }}</flux:heading>
                <ul class="max-h-48 space-y-1 overflow-y-auto text-sm">
                    @foreach ($owner->consents->sortByDesc('recorded_at') as $consent)
                        <li class="flex flex-wrap gap-x-2 text-zinc-600 dark:text-zinc-300">
                            <span class="font-medium">{{ $consent->recorded_at->format('j M Y') }}</span>
                            <span>{{ __('owners.consent.'.($consent->type === App\Enums\ConsentType::REMINDERS ? 'reminders_on' : 'data_on')) }}:</span>
                            <span @class(['text-green-700' => $consent->given, 'text-red-700' => ! $consent->given])>{{ $consent->given ? __('owners.consent.given') : __('owners.consent.withdrawn') }}</span>
                            <span class="text-zinc-500">· {{ __('owners.consent_methods.'.$consent->method->value) }} · {{ $consent->recordedBy?->name }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('vet.common.cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('vet.common.save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="pet-form" class="w-full max-w-2xl">
        <form wire:submit="savePet" class="space-y-6">
            <flux:heading size="lg">{{ $petForm->petId ? __('owners.pet.edit') : __('owners.pet.add') }}</flux:heading>
            @include('partials.owners.pet-fields')
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('vet.common.cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="save-pet" wire:loading.attr="disabled" wire:target="petForm.photo, savePet">{{ __('vet.common.save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="pet-status" class="w-full max-w-lg">
        @if ($pet = $this->activePet)
            <form wire:submit="saveStatus" class="space-y-5">
                <flux:heading size="lg">{{ __('owners.pet_status.title', ['name' => $pet->name]) }}</flux:heading>
                <flux:select wire:model.live="newStatus" :label="__('owners.pet_status.new_status')">
                    @foreach (App\Enums\PetStatus::cases() as $status)
                        <flux:select.option :value="$status->value">{{ __('owners.pet_statuses.'.$status->value) }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input type="date" wire:model="statusDate" :label="__('owners.pet_status.date')" :max="now()->toDateString()" />
                @if ($newStatus !== 'ACTIVE')
                    <flux:callout variant="danger" icon="exclamation-triangle" :text="__('owners.pet_status.warning')" />
                @endif
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">{{ __('vet.common.cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" :variant="$newStatus === 'ACTIVE' ? 'primary' : 'danger'" data-test="confirm-status">{{ __('owners.pet_status.confirm') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <flux:modal name="weights" class="w-full max-w-2xl">
        @if ($pet = $this->activePet)
            <div class="space-y-5">
                <flux:heading size="lg">{{ __('owners.weight.title', ['name' => $pet->name]) }}</flux:heading>

                @if ($this->weights->count() >= 2)
                    <x-weight-chart :weights="$this->weights" />
                @endif

                @can('update', $pet)
                    <form wire:submit="addWeight" class="flex flex-wrap items-end gap-3">
                        <flux:input wire:model="weightKg" type="number" step="0.01" min="0" :label="__('owners.weight.kg')" class="w-36" />
                        <flux:input wire:model="weightDate" type="date" :label="__('owners.weight.date')" :max="now()->toDateString()" class="w-44" />
                        <flux:button type="submit" variant="primary" icon="plus">{{ __('owners.weight.add') }}</flux:button>
                    </form>
                @endcan

                @if ($this->weights->isEmpty())
                    <flux:text>{{ __('owners.weight.none') }}</flux:text>
                @else
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('owners.weight.when') }}</flux:table.column>
                            <flux:table.column>{{ __('owners.weight.kg') }}</flux:table.column>
                            <flux:table.column>{{ __('owners.weight.by') }}</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($this->weights as $weight)
                                <flux:table.row :key="$weight->id">
                                    <flux:table.cell>{{ $weight->recorded_at->format('j M Y') }}</flux:table.cell>
                                    <flux:table.cell class="tabular-nums">{{ rtrim(rtrim(number_format((float) $weight->weight_kg, 3), '0'), '.') }}</flux:table.cell>
                                    <flux:table.cell>{{ $weight->recordedBy?->name ?? '—' }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                @endif
            </div>
        @endif
    </flux:modal>
</section>
