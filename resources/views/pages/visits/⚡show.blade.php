<?php

use App\Enums\AbnormalFlag;
use App\Enums\AccessAction;
use App\Enums\AttachmentType;
use App\Enums\CareKind;
use App\Enums\VisitStatus;
use App\Models\Attachment;
use App\Models\CareRecord;
use App\Models\InventoryItem;
use App\Models\Prescription;
use App\Services\Inventory\InsufficientStock;
use App\Services\Inventory\Stock;
use App\Services\Prescriptions\DoseSuggestion;
use App\Services\Prescriptions\Prescriptions;
use App\Enums\InventoryCategory;
use App\Models\VaccineProduct;
use App\Services\Care\RecordCare;
use App\Models\LabPanel;
use App\Models\LabPanelTemplate;
use App\Models\ServiceType;
use App\Models\Visit;
use App\Services\AccessLogger;
use App\Services\Labs\LabEntry;
use App\Services\Labs\LabFlags;
use App\Services\Records\Attachments;
use App\Services\Visits\VisitRecorder;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/*
 * Visit form (SPEC 6.3): vitals, SOAP notes, diagnoses, procedures, lab panels
 * and follow-up, saved automatically every 10 seconds. The vet signs the visit;
 * after that it is read only and corrections are addenda.
 */
new class extends Component {
    use WithFileUploads;

    #[Locked]
    public string $visitId;

    /** @var array<string, string|null> */
    public array $form = [];

    public ?string $savedAt = null;

    public string $newDiagnosis = '';

    public ?string $procedureServiceId = null;

    public int $procedureQty = 1;

    public string $procedureNotes = '';

    public ?string $labTemplateId = null;

    public ?string $editingPanelId = null;

    public string $labDate = '';

    /** @var array<int, string|null> keyed by analyte position */
    public array $labValues = [];

    public string $labNotes = '';

    public string $addendum = '';

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $file = null;

    public string $fileType = 'LAB_REPORT';

    public string $fileTitle = '';

    /** Vaccine or treatment being added (SPEC 6.4). */
    public string $careKind = 'VACCINE';

    public ?string $careProductId = null;

    public string $careLot = '';

    public string $careExpiry = '';

    public string $careGivenAt = '';

    public string $careNextDue = '';

    public bool $careNoFollowUp = false;

    public string $careReason = '';

    /** Prescription being written (SPEC 6.6). The dose is never filled in for the vet. */
    public ?string $rxItemId = null;

    public string $rxDose = '';

    public string $rxDoseUnit = 'mg';

    public string $rxFrequency = 'Twice a day (BID)';

    public string $rxRoute = 'Oral';

    public string $rxDays = '';

    public string $rxQty = '';

    public string $rxInstructions = '';

    public bool $rxConfirmed = false;

    /** Set while changing an existing prescription. */
    public ?string $rxEditingId = null;

    /** Next dose being set on an existing item. */
    public ?string $nextDoseCareId = null;

    public string $nextDoseDate = '';

    public bool $nextDoseNone = false;

    public string $nextDoseReason = '';

    public function mount(Visit $visit, AccessLogger $accessLog): void
    {
        $this->authorize('viewReason', $visit);
        $this->visitId = $visit->id;
        $this->fillForm($visit);
        $accessLog->log(AccessAction::VIEW, $visit, ownerId: $visit->pet->owner_id);
    }

    public function rendering(\Illuminate\View\View $view): void
    {
        $view->title(__('records.visit_title', ['pet' => $this->visit->pet->name]));
    }

    #[Computed]
    public function visit(): Visit
    {
        return Visit::query()
            ->with(['pet.owner', 'pet.latestWeight', 'vet', 'signedBy', 'appointment', 'diagnoses', 'procedures.serviceType',
                'labPanels.results', 'labPanels.template', 'addenda.author', 'attachments', 'careRecords.vaccineProduct', 'prescriptions.item', 'prescriptions.vet', 'prescriptions.dispensedBy'])
            ->findOrFail($this->visitId);
    }

    #[Computed]
    public function canEdit(): bool
    {
        return auth()->user()->can('update', $this->visit);
    }

    /** Vets may add or change prescriptions on open and signed visits (not on records imported from the old system). */
    #[Computed]
    public function canPrescribe(): bool
    {
        return auth()->user()->can('prescriptions.create') && ! $this->visit->imported;
    }

    /** @return Collection<int, ServiceType> */
    #[Computed]
    public function services(): Collection
    {
        return ServiceType::query()->where('active', true)->orderBy('name')->get();
    }

    /** @return Collection<int, LabPanelTemplate> */
    #[Computed]
    public function templates(): Collection
    {
        $species = $this->visit->pet->species;

        return LabPanelTemplate::query()
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('species')->orWhere('species', $species))
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function labTemplate(): ?LabPanelTemplate
    {
        return $this->labTemplateId ? LabPanelTemplate::query()->find($this->labTemplateId) : null;
    }

    public function autosave(): void
    {
        if (! $this->canEdit) {
            return;
        }

        $validator = validator(['form' => $this->form], $this->rules());
        if ($validator->fails()) {
            return;
        }

        if (app(VisitRecorder::class)->save($this->visit, $this->payload())) {
            $this->savedAt = now()->format('H:i:s');
            unset($this->visit);

            return;
        }

        // Nothing changed: leave the page (and any open window) untouched.
        $this->skipRender();
    }

    public function save(): void
    {
        $this->authorize('update', $this->visit);
        $this->validate($this->rules(), attributes: $this->attributeNames());

        app(VisitRecorder::class)->save($this->visit, $this->payload());
        $this->savedAt = now()->format('H:i:s');
        unset($this->visit);
        Flux::toast(__('records.saved'), variant: 'success');
    }

    public function addDiagnosis(): void
    {
        $this->authorize('update', $this->visit);
        $this->validate(['newDiagnosis' => ['required', 'string', 'max:500']], attributes: ['newDiagnosis' => __('records.diagnoses')]);

        app(VisitRecorder::class)->addDiagnosis($this->visit, $this->newDiagnosis);
        $this->newDiagnosis = '';
        unset($this->visit);
    }

    public function removeDiagnosis(string $id): void
    {
        $this->authorize('update', $this->visit);
        app(VisitRecorder::class)->removeDiagnosis($this->visit, $id);
        unset($this->visit);
    }

    public function addProcedure(): void
    {
        $this->authorize('update', $this->visit);
        $this->validate([
            'procedureServiceId' => ['required', 'exists:service_types,id'],
            'procedureQty' => ['required', 'integer', 'min:1', 'max:999'],
            'procedureNotes' => ['nullable', 'string', 'max:500'],
        ], attributes: ['procedureServiceId' => __('records.procedures')]);

        app(VisitRecorder::class)->addProcedure($this->visit, (string) $this->procedureServiceId, $this->procedureQty, $this->procedureNotes ?: null);
        $this->reset(['procedureServiceId', 'procedureNotes']);
        $this->procedureQty = 1;
        unset($this->visit);
    }

    public function removeProcedure(string $id): void
    {
        $this->authorize('update', $this->visit);
        app(VisitRecorder::class)->removeProcedure($this->visit, $id);
        unset($this->visit);
    }

    public function newLab(): void
    {
        $this->authorize('labs.create');
        abort_unless(config('vet.lab_panels'), 404);
        $this->reset(['editingPanelId', 'labValues', 'labNotes']);
        $this->labTemplateId = $this->templates->firstWhere('name', 'CBC')->id ?? $this->templates->first()?->id;
        $this->labDate = today()->toDateString();
        $this->resetValidation();
        Flux::modal('lab-panel')->show();
    }

    public function editLab(string $panelId): void
    {
        $this->authorize('labs.edit');
        abort_unless($this->canEdit, 403);
        $panel = $this->visit->labPanels->firstWhere('id', $panelId) ?? abort(404);

        $this->editingPanelId = $panel->id;
        $this->labTemplateId = $panel->template_id;
        $this->labDate = $panel->result_date->toDateString();
        $this->labNotes = (string) $panel->notes;
        $this->labValues = [];
        foreach (LabEntry::analytes($panel->template) as $i => $analyte) {
            $this->labValues[$i] = $panel->results->firstWhere('test_name', $analyte['name'])?->value;
        }
        Flux::modal('lab-panel')->show();
    }

    public function updatedLabTemplateId(): void
    {
        $this->labValues = [];
    }

    public function saveLab(): void
    {
        $this->authorize($this->editingPanelId ? 'labs.edit' : 'labs.create');
        abort_unless($this->canEdit, 403);

        $this->validate([
            'labTemplateId' => ['required', Rule::in($this->templates->pluck('id')->all())],
            'labDate' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'labValues.*' => ['nullable', 'string', 'max:50'],
            'labNotes' => ['nullable', 'string', 'max:2000'],
        ], attributes: ['labTemplateId' => __('records.labs.template'), 'labDate' => __('records.labs.result_date')]);

        $template = $this->labTemplate;
        $values = [];
        foreach (LabEntry::analytes($template) as $i => $analyte) {
            $values[$analyte['name']] = $this->labValues[$i] ?? null;
        }

        if (collect($values)->filter(fn ($v) => trim((string) $v) !== '')->isEmpty()) {
            $this->addError('labValues', __('records.labs.empty'));

            return;
        }

        if ($this->editingPanelId) {
            $panel = $this->visit->labPanels->firstWhere('id', $this->editingPanelId) ?? abort(404);
            app(LabEntry::class)->update($panel, $values, $this->labNotes ?: null);
        } else {
            app(LabEntry::class)->create($this->visit->pet, $template, CarbonImmutable::parse($this->labDate), $values, $this->visit, $this->labNotes ?: null);
        }

        Flux::modal('lab-panel')->close();
        Flux::toast(__('records.labs.saved'), variant: 'success');
        unset($this->visit);
    }

    /** Live flag while typing a result. */
    public function previewFlag(?string $value, ?float $low, ?float $high): ?AbnormalFlag
    {
        return LabFlags::flag($value, $low, $high);
    }

    public function sign(): void
    {
        $this->authorize('sign', $this->visit);
        $this->validate($this->rules(), attributes: $this->attributeNames());

        app(VisitRecorder::class)->save($this->visit, $this->payload());
        unset($this->visit);
        try {
            app(VisitRecorder::class)->sign($this->visit, auth()->user());
        } catch (\InvalidArgumentException $e) {
            $this->addError('sign', $e->getMessage());
            Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }
        unset($this->visit, $this->canEdit);
        Flux::toast(__('records.signed'), variant: 'success');
    }

    /** @return Collection<int, VaccineProduct> */
    #[Computed]
    public function careProducts(): Collection
    {
        $species = $this->visit->pet->species;

        return VaccineProduct::query()
            ->where('kind', $this->careKind)
            ->where(fn ($q) => $q->whereNull('species')->orWhere('species', $species))
            ->orderBy('name')
            ->get()
            ->toBase();
    }

    /** True while the vaccine window holds an entry that is not saved yet. */
    public bool $careOpen = false;

    /**
     * The vaccine window was closed (X, Esc or a click outside) without pressing Save:
     * save what was entered, so nothing is lost. If something is missing the window
     * opens again with the problem shown.
     */
    public function closeCare(): void
    {
        if (! $this->careOpen) {
            return;
        }
        if (! $this->careProductId && $this->careLot === '' && ! $this->careNoFollowUp && $this->careKind === CareKind::VACCINE->value) {
            $this->careOpen = false; // nothing entered

            return;
        }

        try {
            $this->saveCare();
        } catch (\Illuminate\Validation\ValidationException $e) {
            Flux::modal('care')->show();
            Flux::toast(__('care.not_saved_yet'), variant: 'warning');
            throw $e;
        }
    }

    /** "Don't save": throw the entry away on purpose. */
    public function discardCare(): void
    {
        $this->careOpen = false;
        $this->resetValidation();
        Flux::modal('care')->close();
    }

    public function newCare(): void
    {
        $this->authorize('care.create');
        $this->careOpen = true;
        $this->reset('careProductId', 'careLot', 'careExpiry', 'careNextDue', 'careNoFollowUp', 'careReason');
        $this->careKind = CareKind::VACCINE->value;
        $this->careGivenAt = ($this->visit->started_at ?? now())->toDateString();
        $this->resetValidation();
        Flux::modal('care')->show();
    }

    public function updatedCareKind(): void
    {
        $this->careProductId = null;
        unset($this->careProducts);
    }

    public function updatedCareProductId(): void
    {
        $this->prefillNextDue();
    }

    public function updatedCareGivenAt(): void
    {
        $this->prefillNextDue();
    }

    private function prefillNextDue(): void
    {
        $product = $this->careProductId ? VaccineProduct::query()->find($this->careProductId) : null;
        if ($this->careGivenAt !== '' && ($next = RecordCare::suggestedNextDue($product, $this->careGivenAt))) {
            $this->careNextDue = $next;
        }
    }

    public function saveCare(): void
    {
        $this->authorize('care.create');
        abort_unless($this->canEdit, 403);

        $this->validate([
            'careKind' => ['required', Rule::in(CareKind::values())],
            'careProductId' => ['nullable', 'exists:vaccine_products,id'],
            'careLot' => ['nullable', 'string', 'max:50'],
            'careExpiry' => ['nullable', 'date'],
            'careGivenAt' => ['required', 'date', 'before_or_equal:today'],
            'careNextDue' => ['nullable', 'required_unless:careNoFollowUp,true', 'date', 'after:careGivenAt'],
            'careReason' => ['nullable', 'required_if:careNoFollowUp,true', 'string', 'max:255'],
        ], [
            'careNextDue.required_unless' => __('care.next_needed'),
            'careReason.required_if' => __('care.reason_needed'),
        ], [
            'careNextDue' => __('care.next_due'), 'careGivenAt' => __('care.given_at'),
        ]);

        $care = app(RecordCare::class);
        $care->record($this->visit->pet, [
            'kind' => $this->careKind,
            'vaccine_product_id' => $this->careProductId ?: null,
            'lot_number' => $this->careLot ?: null,
            'expiry_date' => $this->careExpiry ?: null,
            'given_at' => $this->careGivenAt,
            'next_due_date' => $this->careNoFollowUp ? null : $this->careNextDue,
            'no_follow_up' => $this->careNoFollowUp,
            'follow_up_reason' => $this->careNoFollowUp ? $this->careReason : null,
        ], $this->visit);

        $this->careOpen = false;
        unset($this->visit);
        Flux::modal('care')->close();
        Flux::toast(__('care.saved'), variant: 'success');
        if ($care->stockWarning) {
            Flux::toast($care->stockWarning, variant: 'warning');
        }
    }

    public function editNextDose(string $careId): void
    {
        $this->authorize('care.set-next-dose');
        $care = CareRecord::query()->where('visit_id', $this->visitId)->findOrFail($careId);
        $this->nextDoseCareId = $care->id;
        $this->nextDoseDate = $care->next_due_date?->toDateString() ?? '';
        $this->nextDoseNone = $care->no_follow_up;
        $this->nextDoseReason = (string) $care->follow_up_reason;
        $this->resetValidation();
        Flux::modal('next-dose')->show();
    }

    public function saveNextDose(): void
    {
        $this->authorize('care.set-next-dose');
        $care = CareRecord::query()->where('visit_id', $this->visitId)->findOrFail($this->nextDoseCareId);
        $this->validate([
            'nextDoseDate' => ['nullable', 'required_unless:nextDoseNone,true', 'date', 'after:'.$care->given_at->toDateString()],
            'nextDoseReason' => ['nullable', 'required_if:nextDoseNone,true', 'string', 'max:255'],
        ], [
            'nextDoseDate.required_unless' => __('care.next_needed'),
            'nextDoseReason.required_if' => __('care.reason_needed'),
        ], ['nextDoseDate' => __('care.next_due')]);

        app(RecordCare::class)->setNextDose($care, $this->nextDoseNone ? null : $this->nextDoseDate, $this->nextDoseNone, $this->nextDoseNone ? $this->nextDoseReason : null);
        unset($this->visit);
        Flux::modal('next-dose')->close();
        Flux::toast(__('care.saved'), variant: 'success');
    }

    public function emailCertificate(): void
    {
        $this->authorize('care.view');
        $pet = $this->visit->pet;
        $email = $pet->owner->email;
        if (blank($email)) {
            Flux::toast(__('care.no_email'), variant: 'warning');

            return;
        }

        $pdf = app(\App\Services\Care\VaccinationCertificate::class)->pdf($pet);
        \Illuminate\Support\Facades\Mail::to($email)->send(new \App\Mail\VaccinationCertificateMail(
            $pet->name, (string) app(\App\Support\CurrentClinic::class)->settings()->clinic_name, $pdf, \App\Services\Care\VaccinationCertificate::filename($pet),
        ));
        app(AccessLogger::class)->log(AccessAction::EXPORT, $pet, ownerId: $pet->owner_id, details: ['document' => 'vaccination_certificate', 'channel' => 'email']);
        Flux::toast(__('care.emailed', ['email' => $email]), variant: 'success');
    }

    /** @return Collection<int, InventoryItem> */
    #[Computed]
    public function rxItems(): Collection
    {
        return InventoryItem::query()->where('active', true)->where('category', InventoryCategory::DRUG)->orderBy('name')->get()->toBase();
    }

    #[Computed]
    public function rxItem(): ?InventoryItem
    {
        return $this->rxItemId ? InventoryItem::query()->find($this->rxItemId) : null;
    }

    #[Computed]
    public function rxSuggestion(): ?DoseSuggestion
    {
        return $this->rxItem ? DoseSuggestion::for($this->rxItem, $this->visit->pet) : null;
    }

    public function newRx(): void
    {
        $this->authorize('prescriptions.create');
        abort_unless($this->canPrescribe, 403);
        $this->reset('rxItemId', 'rxDose', 'rxDays', 'rxQty', 'rxInstructions', 'rxConfirmed', 'rxEditingId');
        $this->rxDoseUnit = 'mg';
        $this->rxFrequency = 'Twice a day (BID)';
        $this->rxRoute = 'Oral';
        unset($this->rxItem, $this->rxSuggestion);
        $this->resetValidation();
        Flux::modal('rx')->show();
    }

    public function editRx(string $id): void
    {
        $this->authorize('prescriptions.create');
        abort_unless($this->canPrescribe, 403);
        $rx = Prescription::query()->where('visit_id', $this->visitId)->findOrFail($id);
        if ($rx->dispensed_at !== null) {
            Flux::toast(__('inventory.rx.already_dispensed'), variant: 'danger');

            return;
        }
        $this->rxEditingId = $rx->id;
        $this->rxItemId = $rx->item_id;
        $this->rxDose = Stock::fmt((string) $rx->dose);
        $this->rxDoseUnit = $rx->dose_unit;
        $this->rxFrequency = $rx->frequency;
        $this->rxRoute = (string) $rx->route;
        $this->rxDays = $rx->duration_days ? (string) $rx->duration_days : '';
        $this->rxQty = Stock::fmt((string) $rx->quantity);
        $this->rxInstructions = (string) $rx->instructions;
        $this->rxConfirmed = false;
        unset($this->rxItem, $this->rxSuggestion);
        $this->resetValidation();
        Flux::modal('rx')->show();
    }

    public function updatedRxItemId(): void
    {
        unset($this->rxItem, $this->rxSuggestion);
        $this->rxDose = '';
        $this->rxConfirmed = false;
    }

    /** Fills the dose field only when the vet clicks "Use … mg". */
    public function useSuggested(string $value): void
    {
        $this->rxDose = $value;
        $this->rxDoseUnit = 'mg';
    }

    /** Units per dose for the suggested quantity, from the dose the vet typed. */
    public function rxUnitsPerDose(): ?string
    {
        $item = $this->rxItem;
        if (! $item || ! is_numeric($this->rxDose)) {
            return null;
        }
        if ($this->rxDoseUnit !== 'mg') {
            return $this->rxDose;
        }
        if ($item->strength_value === null || (float) $item->strength_value <= 0 || ! str_starts_with(strtolower((string) $item->strength_unit), 'mg')) {
            return null;
        }

        return (string) ((float) $this->rxDose / (float) $item->strength_value);
    }

    public function saveRx(): void
    {
        $this->authorize('prescriptions.create');
        abort_unless($this->canPrescribe, 403);

        $this->validate([
            'rxItemId' => ['required', Rule::exists('inventory_items', 'id')->where('active', true)->where('category', InventoryCategory::DRUG->value)],
            'rxDose' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'rxDoseUnit' => ['required', 'string', 'max:20'],
            'rxFrequency' => ['required', 'string', 'max:100'],
            'rxRoute' => ['nullable', 'string', 'max:50'],
            'rxDays' => ['nullable', 'integer', 'min:1', 'max:365'],
            'rxQty' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'rxInstructions' => ['nullable', 'string', 'max:2000'],
            'rxConfirmed' => ['accepted'],
        ], ['rxConfirmed.accepted' => __('inventory.rx.confirm_needed')], [
            'rxItemId' => __('inventory.rx.drug'), 'rxDose' => __('inventory.rx.dose'), 'rxQty' => __('inventory.rx.quantity'), 'rxDays' => __('inventory.rx.duration'),
        ]);

        $rxData = [
            'item_id' => (string) $this->rxItemId,
            'dose' => $this->rxDose,
            'dose_unit' => $this->rxDoseUnit,
            'frequency' => $this->rxFrequency,
            'route' => $this->rxRoute ?: null,
            'duration_days' => $this->rxDays,
            'quantity' => $this->rxQty,
            'instructions' => $this->rxInstructions ?: null,
        ];
        $rxService = app(Prescriptions::class);
        try {
            if ($this->rxEditingId) {
                $rxService->update(Prescription::query()->where('visit_id', $this->visitId)->findOrFail($this->rxEditingId), $rxData, auth()->user());
            } else {
                $rxService->prescribe($this->visit, $rxData, auth()->user());
            }
        } catch (\InvalidArgumentException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }

        $this->rxEditingId = null;
        unset($this->visit);
        Flux::modal('rx')->close();
        Flux::toast(__('inventory.rx.saved'), variant: 'success');
    }

    public function dispenseRx(string $id): void
    {
        $this->authorize('prescriptions.dispense');
        $rx = Prescription::query()->where('visit_id', $this->visitId)->findOrFail($id);

        try {
            app(Prescriptions::class)->dispense($rx, auth()->user());
        } catch (InsufficientStock|\InvalidArgumentException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }

        unset($this->visit);
        Flux::toast(__('inventory.rx.dispensed'), variant: 'success');
    }

    public function cancelRx(string $id): void
    {
        $this->authorize('prescriptions.create');
        abort_unless($this->canPrescribe, 403);
        $rx = Prescription::query()->where('visit_id', $this->visitId)->findOrFail($id);

        try {
            app(Prescriptions::class)->cancel($rx);
        } catch (\InvalidArgumentException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }
        unset($this->visit);
    }

    /** Opens the visit's invoice (SPEC 6.7), creating the draft from the visit if needed. */
    public function openInvoice(): void
    {
        $this->authorize('billing.create-invoice');
        $invoice = app(\App\Services\Billing\Invoices::class)->draftForVisit($this->visit);
        $this->redirectRoute('invoices.show', $invoice, navigate: true);
    }

    public function addAddendum(): void
    {
        $this->authorize('addAddendum', $this->visit);
        $this->validate(['addendum' => ['required', 'string', 'max:5000']], attributes: ['addendum' => __('records.addenda')]);

        app(VisitRecorder::class)->addAddendum($this->visit, auth()->user(), $this->addendum);
        $this->addendum = '';
        unset($this->visit);
        Flux::toast(__('records.addendum_saved'), variant: 'success');
    }

    public function uploadFile(): void
    {
        $this->authorize('create', Attachment::class);
        $this->validate([
            'file' => ['required', 'file', 'max:'.Attachments::MAX_KB, 'mimes:pdf,jpg,jpeg,png,heic'],
            'fileType' => ['required', Rule::enum(AttachmentType::class)],
            'fileTitle' => ['required', 'string', 'max:255'],
        ], attributes: ['file' => __('records.upload.file'), 'fileTitle' => __('records.upload.doc_title')]);

        try {
            app(Attachments::class)->upload($this->file, $this->visit->pet->owner, $this->visit->pet, AttachmentType::from($this->fileType),
                $this->fileTitle, today(), $this->visit);
        } catch (InvalidArgumentException $e) {
            $this->addError('file', $e->getMessage());

            return;
        }

        $this->reset(['file', 'fileTitle']);
        Flux::modal('visit-upload')->close();
        Flux::toast(__('records.upload.saved'), variant: 'success');
        unset($this->visit);
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        return [
            'form.reason' => ['nullable', 'string', 'max:255'],
            'form.weight_kg' => ['nullable', 'numeric', 'min:0.01', 'max:999'],
            'form.temperature_c' => ['nullable', 'numeric', 'min:25', 'max:45'],
            'form.heart_rate' => ['nullable', 'integer', 'min:1', 'max:600'],
            'form.respiratory_rate' => ['nullable', 'integer', 'min:1', 'max:300'],
            'form.subjective' => ['nullable', 'string', 'max:20000'],
            'form.objective' => ['nullable', 'string', 'max:20000'],
            'form.assessment' => ['nullable', 'string', 'max:20000'],
            'form.plan' => ['nullable', 'string', 'max:20000'],
            'form.follow_up_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<string, string> */
    private function attributeNames(): array
    {
        return collect(VisitRecorder::FIELDS)->mapWithKeys(fn ($f) => ["form.$f" => __("records.fields.$f")])->all();
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return collect(VisitRecorder::FIELDS)->mapWithKeys(function ($f) {
            $value = $this->form[$f] ?? null;

            return [$f => is_string($value) && trim($value) === '' ? null : $value];
        })->all();
    }

    private function fillForm(Visit $visit): void
    {
        // Livewire sends public properties to the browser, so people who may only see
        // the reason never receive the notes at all (SPEC 4).
        if (! auth()->user()->can('viewNotes', $visit)) {
            $this->form = ['reason' => $visit->reason];

            return;
        }

        $this->form = [
            'reason' => $visit->reason,
            'weight_kg' => $visit->weight_kg !== null ? rtrim(rtrim((string) $visit->weight_kg, '0'), '.') : null,
            'temperature_c' => $visit->temperature_c !== null ? (string) $visit->temperature_c : null,
            'heart_rate' => $visit->heart_rate !== null ? (string) $visit->heart_rate : null,
            'respiratory_rate' => $visit->respiratory_rate !== null ? (string) $visit->respiratory_rate : null,
            'subjective' => $visit->subjective,
            'objective' => $visit->objective,
            'assessment' => $visit->assessment,
            'plan' => $visit->plan,
            'follow_up_date' => $visit->follow_up_date?->toDateString(),
        ];
    }
}; ?>

@php
    $visit = $this->visit;
    $pet = $visit->pet;
    $canNotes = auth()->user()->can('viewNotes', $visit);
    $edit = $this->canEdit;
    $flagColor = fn ($flag) => match ($flag) { AbnormalFlag::LOW => 'text-blue-700 font-semibold', AbnormalFlag::HIGH => 'text-red-700 font-semibold', default => 'text-zinc-500' };
@endphp

<section class="w-full max-w-5xl space-y-6" @if ($edit) wire:poll.10s="autosave" @endif>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <x-back-link :href="route('owners.show', $pet->owner_id)" :to="$pet->owner->full_name" />
            <flux:heading size="xl">{{ __('records.visit_title', ['pet' => $pet->name]) }}</flux:heading>
            <dl class="mt-2 grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:flex sm:flex-wrap" data-test="visit-facts">
                @foreach ([
                    ['calendar', __('records.facts.date'), $visit->started_at->format('D, j M Y')],
                    ['clock', __('records.facts.time'), $visit->started_at->format('g:i A')],
                    ['user', __('records.facts.vet'), $visit->vet->name ?? '—'],
                    ['heart', __('records.facts.patient'), $pet->speciesLabel().($pet->ageLabel() ? ' · '.$pet->ageLabel() : '')],
                ] as [$icon, $label, $value])
                    <div class="min-w-0">
                        <dt class="flex items-center gap-1 text-xs font-medium uppercase tracking-wide text-zinc-500"><flux:icon :name="$icon" variant="micro" />{{ $label }}</dt>
                        <dd class="truncate font-medium text-zinc-800 dark:text-zinc-100">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>
            @if ($pet->alerts || $pet->allergies)
                <div class="mt-2 inline-flex flex-wrap gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-1 text-sm text-red-800">
                    @if ($pet->allergies)<span><strong>{{ __('owners.pet.allergies') }}:</strong> {{ $pet->allergies }}</span>@endif
                    @if ($pet->alerts)<span><strong>{{ __('records.alerts') }}:</strong> {{ $pet->alerts }}</span>@endif
                </div>
            @endif
        </div>
        <div class="flex flex-col items-end gap-2">
            <flux:badge :color="$visit->status === VisitStatus::OPEN ? 'amber' : 'green'">{{ __('records.visit_status.'.$visit->status->value) }}</flux:badge>
            <div class="flex flex-wrap justify-end gap-2">
                <flux:button size="sm" icon="printer" :href="route('visits.print', $visit)" target="_blank">{{ __('records.print_visit') }}</flux:button>
                @can('billing.create-invoice')
                    <flux:button size="sm" icon="receipt-percent" wire:click="openInvoice">{{ __('billing.invoice_for_visit') }}</flux:button>
                @endcan
            </div>
            @if ($visit->signed_at)
                <flux:text size="sm">{{ __('records.signed_by', ['name' => $visit->signedBy->name ?? '—', 'date' => $visit->signed_at->format('j M Y H:i')]) }}</flux:text>
            @elseif ($edit)
                <flux:text size="sm" class="text-zinc-500">{{ $savedAt ? __('records.saved_at', ['time' => $savedAt]) : __('records.autosave') }}</flux:text>
            @endif
        </div>
    </div>

    @if (! $canNotes)
        <flux:callout icon="information-circle">{{ __('records.reason_only') }}</flux:callout>
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:heading>{{ __('records.fields.reason') }}</flux:heading>
            <flux:text>{{ $visit->reason ?: '—' }}</flux:text>
        </div>
    @else
        <form wire:submit="save" class="space-y-6">
            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <flux:heading class="mb-3">{{ __('records.vitals') }}</flux:heading>
                <div class="grid items-start gap-4 *:min-w-0 [&_input]:min-w-0 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-5">
                    <div class="sm:col-span-2 lg:col-span-3 2xl:col-span-5">
                        <flux:input wire:model="form.reason" :label="__('records.fields.reason')" :disabled="! $edit" />
                    </div>
                    <div class="space-y-1">
                        <flux:input wire:model="form.weight_kg" inputmode="decimal" :label="__('records.fields.weight_kg')" :disabled="! $edit" />
                        @if ($pet->latestWeight)<flux:text size="sm" class="text-zinc-500">{{ __('records.last_weight', ['kg' => (float) $pet->latestWeight->weight_kg, 'date' => $pet->latestWeight->recorded_at->format('j M Y')]) }}</flux:text>@endif
                    </div>
                    <flux:input wire:model="form.temperature_c" inputmode="decimal" :label="__('records.fields.temperature_c')" :disabled="! $edit" />
                    <flux:input wire:model="form.heart_rate" inputmode="numeric" :label="__('records.fields.heart_rate')" :disabled="! $edit" />
                    <flux:input wire:model="form.respiratory_rate" inputmode="numeric" :label="__('records.fields.respiratory_rate')" :disabled="! $edit" />
                    <flux:input type="date" wire:model="form.follow_up_date" :label="__('records.fields.follow_up_date')" :disabled="! $edit" />
                </div>
            </div>

            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <flux:heading class="mb-3">{{ __('records.soap') }}</flux:heading>
                <div class="grid gap-4 lg:grid-cols-2">
                    @foreach (['subjective', 'objective', 'assessment', 'plan'] as $field)
                        <flux:textarea wire:model="form.{{ $field }}" rows="5" :label="__('records.fields.'.$field)" :disabled="! $edit" />
                    @endforeach
                </div>
            </div>

            @if ($edit)
                <div class="flex justify-end gap-2">
                    <flux:button type="submit">{{ __('records.save') }}</flux:button>
                    @can('sign', $visit)
                        <flux:button variant="primary" icon="pencil-square" wire:click="sign" wire:confirm="{{ __('records.sign_confirm') }}">{{ __('records.sign') }}</flux:button>
                    @endcan
                </div>
            @endif
        </form>

        <div class="grid gap-6 lg:grid-cols-2">
            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <flux:heading class="mb-3">{{ __('records.diagnoses') }}</flux:heading>
                <ul class="mb-3 space-y-1">
                    @forelse ($visit->diagnoses as $d)
                        <li wire:key="dx-{{ $d->id }}" class="flex items-center justify-between gap-2 text-sm">
                            <span>• {{ $d->text }}</span>
                            @if ($edit)
                                <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="removeDiagnosis('{{ $d->id }}')" :aria-label="__('records.remove')" />
                            @endif
                        </li>
                    @empty
                        <li class="text-sm text-zinc-400">{{ __('records.none') }}</li>
                    @endforelse
                </ul>
                @if ($edit)
                    <form wire:submit="addDiagnosis" class="flex gap-2">
                        <flux:input wire:model="newDiagnosis" :placeholder="__('records.diagnosis_placeholder')" class="flex-1" />
                        <flux:button type="submit" icon="plus">{{ __('records.add_diagnosis') }}</flux:button>
                    </form>
                    @error('newDiagnosis') <flux:text size="sm" class="mt-1 text-red-600">{{ $message }}</flux:text> @enderror
                @endif
            </div>

            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <flux:heading class="mb-3">{{ __('records.procedures') }}</flux:heading>
                <ul class="mb-3 space-y-1">
                    @forelse ($visit->procedures as $p)
                        <li wire:key="px-{{ $p->id }}" class="flex items-center justify-between gap-2 text-sm">
                            <span>• {{ $p->serviceType->name ?? '—' }} × {{ $p->quantity }}{{ $p->notes ? ' – '.$p->notes : '' }}</span>
                            @if ($edit)
                                <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="removeProcedure('{{ $p->id }}')" :aria-label="__('records.remove')" />
                            @endif
                        </li>
                    @empty
                        <li class="text-sm text-zinc-400">{{ __('records.none') }}</li>
                    @endforelse
                </ul>
                @if ($edit)
                    <form wire:submit="addProcedure" class="grid grid-cols-6 gap-2">
                        <div class="col-span-4">
                            <flux:select wire:model="procedureServiceId">
                                <flux:select.option value="">{{ __('records.procedures') }}…</flux:select.option>
                                @foreach ($this->services as $service)
                                    <flux:select.option :value="$service->id">{{ $service->name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                        <flux:input type="number" min="1" wire:model="procedureQty" :aria-label="__('records.quantity')" />
                        <flux:button type="submit" icon="plus" :aria-label="__('records.add_procedure')" />
                        <div class="col-span-6"><flux:input wire:model="procedureNotes" :placeholder="__('records.notes')" /></div>
                    </form>
                    @error('procedureServiceId') <flux:text size="sm" class="mt-1 text-red-600">{{ $message }}</flux:text> @enderror
                @endif
            </div>
        </div>
    @endif

    {{-- Vaccines and care (SPEC 6.4) --}}
    @can('care.view')
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900" data-test="care-section">
            <div class="mb-3 flex items-center justify-between">
                <flux:heading>{{ __('care.title') }}</flux:heading>
                <div class="flex gap-2">
                    @if ($visit->careRecords->where('kind', CareKind::VACCINE)->isNotEmpty())
                        <flux:button size="sm" icon="printer" :href="route('pets.certificate', $pet)" target="_blank">{{ __('care.certificate_pdf') }}</flux:button>
                        <flux:button size="sm" icon="envelope" wire:click="emailCertificate">{{ __('care.email_certificate') }}</flux:button>
                    @endif
                    @if ($this->canEdit)
                        @can('care.create')
                            <flux:button size="sm" icon="plus" wire:click="newCare">{{ __('care.add') }}</flux:button>
                        @endcan
                    @endif
                </div>
            </div>
            @error('sign') <flux:callout variant="danger" icon="exclamation-triangle" class="mb-3">{{ $message }}</flux:callout> @enderror
            <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                @forelse ($visit->careRecords as $care)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2" wire:key="care-{{ $care->id }}">
                        <div>
                            <span class="font-medium">{{ $care->vaccineProduct->name ?? __('records.care_kind.'.$care->kind->value) }}</span>
                            <span class="text-zinc-500">· {{ $care->given_at->format('j M Y') }}{{ $care->lot_number ? ' · '.__('care.lot').' '.$care->lot_number : '' }}</span>
                        </div>
                        <div class="flex items-center gap-2">
                            @if ($care->next_due_date)
                                <flux:badge size="sm" color="teal">{{ __('care.next_due') }}: {{ $care->next_due_date->format('j M Y') }}</flux:badge>
                            @elseif ($care->no_follow_up)
                                <flux:badge size="sm" color="zinc">{{ __('care.no_follow_up') }}</flux:badge>
                            @else
                                <flux:badge size="sm" color="red">{{ __('care.missing_next') }}</flux:badge>
                            @endif
                            @can('care.set-next-dose')
                                <flux:button size="xs" variant="ghost" icon="calendar" wire:click="editNextDose('{{ $care->id }}')">{{ __('care.set_next') }}</flux:button>
                            @endcan
                        </div>
                    </li>
                @empty
                    <li class="py-2 text-zinc-400">{{ __('care.none') }}</li>
                @endforelse
            </ul>
        </div>
    @endcan

    {{-- Prescriptions (SPEC 6.6) --}}
    @can('prescriptions.view')
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900" data-test="rx-section">
            <div class="mb-3 flex items-center justify-between">
                <flux:heading>{{ __('inventory.rx.title') }}</flux:heading>
                @if ($this->canPrescribe)
                    <flux:button size="sm" icon="plus" wire:click="newRx">{{ __('inventory.rx.add') }}</flux:button>
                @endif
            </div>
            <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                @forelse ($visit->prescriptions as $rx)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2" wire:key="rx-{{ $rx->id }}">
                        <div>
                            <span class="font-medium">{{ $rx->item->name }}</span>
                            @if ($rx->item->is_controlled) <flux:badge size="sm" color="red">{{ __('inventory.rx.controlled') }}</flux:badge> @endif
                            @if ($visit->signed_at && $rx->getAttribute('created_at')?->gt($visit->signed_at))
                                <flux:badge size="sm" color="sky">{{ __('inventory.rx.after_signing', ['date' => $rx->getAttribute('created_at')->format('j M Y')]) }}</flux:badge>
                            @endif
                            <div class="text-zinc-500">
                                {{ Stock::fmt((string) $rx->dose) }} {{ $rx->dose_unit }} · {{ $rx->frequency }}{{ $rx->route ? ' · '.$rx->route : '' }}{{ $rx->duration_days ? ' · '.__('inventory.rx.for_days', ['days' => $rx->duration_days]) : '' }}
                                · {{ __('inventory.rx.quantity') }}: {{ Stock::fmt((string) $rx->quantity) }} {{ $rx->item->unit }}
                            </div>
                            @if ($rx->weight_used_kg !== null)
                                <div class="text-xs text-zinc-400">{{ __('inventory.rx.weight') }} {{ Stock::fmt((string) $rx->weight_used_kg) }} kg</div>
                            @endif
                        </div>
                        <div class="flex items-center gap-2">
                            @if ($rx->dispensed_at)
                                <flux:badge size="sm" color="green">{{ __('inventory.rx.dispensed_by', ['date' => $rx->dispensed_at->format('j M H:i'), 'name' => $rx->dispensedBy->name ?? '']) }}</flux:badge>
                            @else
                                @can('prescriptions.dispense')
                                    <flux:button size="xs" variant="primary" icon="check" wire:click="dispenseRx('{{ $rx->id }}')" wire:confirm="{{ __('inventory.rx.dispense_confirm') }}">{{ __('inventory.rx.dispense') }}</flux:button>
                                @endcan
                                @if ($this->canPrescribe)
                                    <flux:button size="xs" variant="ghost" icon="pencil-square" wire:click="editRx('{{ $rx->id }}')">{{ __('inventory.rx.edit') }}</flux:button>
                                    <flux:button size="xs" variant="ghost" icon="trash" wire:click="cancelRx('{{ $rx->id }}')" wire:confirm="{{ __('inventory.rx.cancel_confirm') }}" :aria-label="__('inventory.rx.cancel')" />
                                @endif
                            @endif
                            <flux:button size="xs" variant="ghost" icon="printer" :href="route('prescriptions.print', $rx)" target="_blank">{{ __('inventory.rx.print') }}</flux:button>
                        </div>
                    </li>
                @empty
                    <li class="py-2 text-zinc-400">{{ __('inventory.rx.none') }}</li>
                @endforelse
            </ul>
        </div>
    @endcan

    {{-- Lab panels: only when switched on, or to show panels entered earlier. Lab results are otherwise uploaded as "Lab report" files. --}}
    @if (config('vet.lab_panels') || $visit->labPanels->isNotEmpty())
    @can('labs.view')
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="mb-3 flex items-center justify-between">
                <flux:heading>{{ __('records.labs.title') }}</flux:heading>
                @if ($edit && config('vet.lab_panels') && auth()->user()->can('labs.create'))
                    <flux:button size="sm" icon="plus" wire:click="newLab">{{ __('records.labs.add') }}</flux:button>
                @endif
            </div>
            @forelse ($visit->labPanels as $panel)
                <div wire:key="lab-{{ $panel->id }}" class="mb-4">
                    <div class="mb-1 flex items-center justify-between">
                        <flux:text class="font-medium">{{ $panel->template->name ?? __('records.lab') }} · {{ $panel->result_date->format('j M Y') }}</flux:text>
                        @if ($edit && auth()->user()->can('labs.edit'))
                            <flux:button size="xs" variant="ghost" icon="pencil" wire:click="editLab('{{ $panel->id }}')" />
                        @endif
                    </div>
                    <table class="w-full text-sm">
                        <thead class="text-start text-xs text-zinc-500"><tr><th class="py-1 text-start">{{ __('records.labs.test') }}</th><th class="text-end">{{ __('records.labs.value') }}</th><th class="ps-2 text-start">{{ __('records.labs.unit') }}</th><th class="text-start">{{ __('records.labs.range') }}</th><th class="text-start">{{ __('records.labs.flag') }}</th></tr></thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @foreach ($panel->results as $r)
                                <tr>
                                    <td class="py-1">{{ $r->test_name }}</td>
                                    <td class="text-end {{ $flagColor($r->abnormal) }}">{{ $r->value }}</td>
                                    <td class="ps-2 text-zinc-500">{{ $r->unit }}</td>
                                    <td class="text-zinc-500">{{ $r->reference_low !== null || $r->reference_high !== null ? (float) $r->reference_low.' – '.(float) $r->reference_high : __('records.labs.no_range') }}</td>
                                    <td class="{{ $flagColor($r->abnormal) }}">{{ $r->abnormal ? __('records.labs.flags.'.$r->abnormal->value) : '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if ($panel->notes)<flux:text size="sm" class="mt-1">{{ $panel->notes }}</flux:text>@endif
                </div>
            @empty
                <flux:text size="sm" class="text-zinc-400">{{ __('records.none') }}</flux:text>
            @endforelse
        </div>
    @endcan
    @endif

    {{-- Files --}}
    @can('viewAny', Attachment::class)
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="mb-3 flex items-center justify-between">
                <flux:heading>{{ __('records.types.file') }}</flux:heading>
                @can('create', Attachment::class)
                    <flux:modal.trigger name="visit-upload"><flux:button size="sm" icon="arrow-up-tray">{{ __('records.upload.button') }}</flux:button></flux:modal.trigger>
                @endcan
            </div>
            @forelse ($visit->attachments as $a)
                <a wire:key="file-{{ $a->id }}" href="{{ route('attachments.show', $a) }}" wire:navigate class="flex items-center gap-2 py-1 text-sm hover:underline">
                    <flux:icon.document-text variant="mini" /> {{ $a->title }} <span class="text-zinc-500">· {{ __('records.attachment_type.'.$a->type->value) }}</span>
                </a>
            @empty
                <flux:text size="sm" class="text-zinc-400">{{ __('records.none') }}</flux:text>
            @endforelse
        </div>
    @endcan

    {{-- Addenda --}}
    @if ($canNotes && ($visit->status === VisitStatus::SIGNED || $visit->imported))
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:heading class="mb-3">{{ __('records.addenda') }}</flux:heading>
            <div class="space-y-3">
                @forelse ($visit->addenda->sortBy('created_at') as $add)
                    <div wire:key="add-{{ $add->id }}" class="border-s-4 border-amber-300 ps-3">
                        <flux:text size="sm" class="text-zinc-500">{{ __('records.by_at', ['name' => $add->author->name ?? '—', 'date' => $add->created_at?->format('j M Y H:i')]) }}</flux:text>
                        <div class="whitespace-pre-line text-sm">{{ $add->text }}</div>
                    </div>
                @empty
                    <flux:text size="sm" class="text-zinc-400">{{ __('records.none') }}</flux:text>
                @endforelse
            </div>
            @can('addAddendum', $visit)
                <form wire:submit="addAddendum" class="mt-4 space-y-2">
                    <flux:textarea wire:model="addendum" rows="3" :placeholder="__('records.addendum_placeholder')" />
                    @error('addendum') <flux:text size="sm" class="text-red-600">{{ $message }}</flux:text> @enderror
                    <flux:button type="submit" size="sm">{{ __('records.add_addendum') }}</flux:button>
                </form>
            @endcan
        </div>
    @endif

    {{-- Lab entry grid --}}
    <flux:modal name="lab-panel" class="w-full max-w-2xl">
        <form wire:submit="saveLab" class="space-y-4">
            <flux:heading size="lg">{{ __('records.labs.add') }}</flux:heading>
            <div class="grid gap-4 sm:grid-cols-2">
                <x-search-select model="labTemplateId" live :label="__('records.labs.template')" :disabled="(bool) $editingPanelId"
                    :options="$this->templates->mapWithKeys(fn ($t) => [$t->id => $t->name.($t->species ? ' ('.__('owners.species.'.$t->species->value).')' : '')])->all()" />
                <flux:input type="date" wire:model="labDate" :label="__('records.labs.result_date')" :disabled="(bool) $editingPanelId" />
            </div>
            @if ($this->labTemplate)
                <flux:text size="sm" class="text-zinc-500">{{ __('records.labs.ranges_hint') }}</flux:text>
                <div class="max-h-96 overflow-y-auto">
                    <table class="w-full text-sm">
                        <thead class="sticky top-0 bg-white text-xs text-zinc-500 dark:bg-zinc-900"><tr><th class="py-1 text-start">{{ __('records.labs.test') }}</th><th class="text-start">{{ __('records.labs.value') }}</th><th class="text-start">{{ __('records.labs.unit') }}</th><th class="text-start">{{ __('records.labs.range') }}</th><th></th></tr></thead>
                        <tbody>
                            @foreach (LabEntry::analytes($this->labTemplate) as $i => $an)
                                @php($flag = $this->previewFlag($labValues[$i] ?? null, $an['referenceLow'], $an['referenceHigh']))
                                <tr wire:key="an-{{ $labTemplateId }}-{{ $i }}">
                                    <td class="py-1 pe-2">{{ $an['name'] }}</td>
                                    <td class="pe-2"><flux:input size="sm" wire:model.live.debounce.400ms="labValues.{{ $i }}" class="w-28" /></td>
                                    <td class="pe-2 text-zinc-500">{{ $an['unit'] }}</td>
                                    <td class="pe-2 text-zinc-500">{{ $an['referenceLow'] !== null || $an['referenceHigh'] !== null ? $an['referenceLow'].' – '.$an['referenceHigh'] : __('records.labs.no_range') }}</td>
                                    <td class="{{ $flagColor($flag) }}">{{ $flag && $flag !== AbnormalFlag::NORMAL ? __('records.labs.flags.'.$flag->value) : '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @error('labValues') <flux:text size="sm" class="text-red-600">{{ $message }}</flux:text> @enderror
            @endif
            <flux:textarea wire:model="labNotes" rows="2" :label="__('records.notes')" />
            <div class="flex justify-end"><flux:button type="submit" variant="primary">{{ __('records.save') }}</flux:button></div>
        </form>
    </flux:modal>

    @can('prescriptions.create')
        <flux:modal name="rx" class="w-full max-w-xl">
            <form wire:submit="saveRx" class="space-y-4">
                <flux:heading size="lg">{{ $rxEditingId ? __('inventory.rx.edit_title') : __('inventory.rx.add') }}</flux:heading>
                @if ($visit->signed_at)
                    <flux:callout icon="information-circle" color="sky">{{ __('inventory.rx.signed_note') }}</flux:callout>
                @endif
                <x-search-select model="rxItemId" live :label="__('inventory.rx.drug')" :placeholder="__('inventory.rx.choose')"
                    :options="$this->rxItems->mapWithKeys(fn ($i) => [$i->id => $i->name.($i->strength_value !== null ? ' — '.Stock::fmt((string) $i->strength_value).' '.$i->strength_unit : '')])->all()" />

                @if ($s = $this->rxSuggestion)
                    <div class="rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700" data-test="dose-suggestion">
                        @if ($s->weightKg === null)
                            <flux:text class="text-amber-600">{{ __('inventory.rx.no_weight') }}</flux:text>
                        @else
                            <div>{{ __('inventory.rx.weight_used', ['kg' => Stock::fmt($s->weightKg), 'date' => $s->weighedAt?->format('j M Y')]) }}</div>
                            @if ($s->stale)
                                <div class="mt-1 text-amber-600">{{ __('inventory.rx.stale') }}</div>
                            @endif
                            @if ($s->hasRange())
                                <div class="mt-1 font-medium">
                                    {{ __('inventory.rx.suggested', ['min' => $s->minMg, 'max' => $s->maxMg]) }}
                                    @if ($s->minUnits) {{ __('inventory.rx.suggested_units', ['min' => $s->minUnits, 'max' => $s->maxUnits, 'unit' => $s->unit]) }} @endif
                                </div>
                                <div class="mt-2 flex gap-2">
                                    <flux:button size="xs" wire:click="useSuggested('{{ $s->minMg }}')">{{ __('inventory.rx.use', ['value' => $s->minMg]) }}</flux:button>
                                    @if ($s->maxMg !== $s->minMg)
                                        <flux:button size="xs" wire:click="useSuggested('{{ $s->maxMg }}')">{{ __('inventory.rx.use', ['value' => $s->maxMg]) }}</flux:button>
                                    @endif
                                </div>
                            @else
                                <div class="mt-1 text-zinc-500">{{ __('inventory.rx.no_range') }}</div>
                            @endif
                        @endif
                    </div>
                @endif

                <div class="grid gap-3 sm:grid-cols-3">
                    <flux:input wire:model.live.debounce.400ms="rxDose" type="number" step="any" :label="__('inventory.rx.dose')" />
                    <flux:select wire:model.live="rxDoseUnit" :label="__('inventory.rx.dose_unit')">
                        <flux:select.option value="mg">mg</flux:select.option>
                        @if ($this->rxItem)
                            <flux:select.option :value="$this->rxItem->unit">{{ $this->rxItem->unit }}</flux:select.option>
                        @endif
                    </flux:select>
                    <flux:select wire:model.live="rxRoute" :label="__('inventory.rx.route')">
                        @foreach (Prescriptions::ROUTES as $r)
                            <flux:select.option :value="$r">{{ $r }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model.live="rxFrequency" :label="__('inventory.rx.frequency')" class="sm:col-span-2">
                        @foreach (array_keys(Prescriptions::FREQUENCIES) as $f)
                            <flux:select.option :value="$f">{{ $f }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model.live.debounce.400ms="rxDays" type="number" min="1" :label="__('inventory.rx.duration')" />
                </div>
                @php($suggestedQty = Prescriptions::suggestedQuantity($this->rxUnitsPerDose(), $rxFrequency, $rxDays !== '' ? (int) $rxDays : null))
                <flux:input wire:model="rxQty" type="number" step="any" :label="__('inventory.rx.quantity')"
                            :description="$this->rxItem ? __('inventory.rx.quantity_hint', ['unit' => $this->rxItem->unit, 'qty' => $suggestedQty ?? '—']) : null" />
                <flux:textarea wire:model="rxInstructions" rows="2" :label="__('inventory.rx.instructions')" />
                <flux:checkbox wire:model="rxConfirmed" :label="__('inventory.rx.confirm')" />
                @error('rxConfirmed') <flux:text size="sm" class="text-red-600">{{ $message }}</flux:text> @enderror
                <flux:button type="submit" variant="primary">{{ __('vet.common.save') }}</flux:button>
            </form>
        </flux:modal>
    @endcan

    <flux:modal name="care" class="w-full max-w-lg" x-on:close="$wire.closeCare()">
        <form wire:submit="saveCare" class="space-y-4">
            <flux:heading size="lg">{{ __('care.add') }}</flux:heading>
            <flux:text size="sm" class="-mt-2">{{ __('care.autosave_hint') }}</flux:text>
            @if ($errors->hasAny(['careKind', 'careProductId', 'careLot', 'careExpiry', 'careGivenAt', 'careNextDue', 'careReason']))
                <flux:callout variant="danger" icon="exclamation-triangle" :heading="__('care.fix_first')" data-test="care-errors">
                    <ul class="list-disc ps-4 text-sm">
                        @foreach (['careKind', 'careProductId', 'careLot', 'careExpiry', 'careGivenAt', 'careNextDue', 'careReason'] as $f)
                            @foreach ($errors->get($f) as $msg)<li>{{ $msg }}</li>@endforeach
                        @endforeach
                    </ul>
                </flux:callout>
            @endif
            <flux:radio.group wire:model.live="careKind" variant="segmented" size="sm" :label="__('care.kind')">
                @foreach (CareKind::cases() as $k)
                    <flux:radio :value="$k->value" :label="__('records.care_kind.'.$k->value)" />
                @endforeach
            </flux:radio.group>
            <x-search-select model="careProductId" live :label="__('care.product')" :placeholder="__('care.choose_product')"
                :options="$this->careProducts->mapWithKeys(fn ($p) => [$p->id => $p->name.($p->default_interval_days ? ' ('.$p->default_interval_days.' d)' : '')])->all()" />
            <div class="grid gap-3 sm:grid-cols-3">
                <flux:input wire:model.live="careGivenAt" type="date" :label="__('care.given_at')" />
                <flux:input wire:model="careLot" :label="__('care.lot')" />
                <flux:input wire:model="careExpiry" type="date" :label="__('care.expiry')" />
            </div>
            <flux:switch wire:model.live="careNoFollowUp" :label="__('care.no_follow_up')" />
            @if ($careNoFollowUp)
                <flux:input wire:model="careReason" :label="__('care.reason')" />
            @else
                <flux:input wire:model="careNextDue" type="date" :label="__('care.next_due')" :description="__('care.next_due_hint')" />
            @endif
            <div class="flex items-center justify-between gap-2">
                <flux:button variant="ghost" size="sm" wire:click="discardCare" data-test="care-discard">{{ __('care.discard') }}</flux:button>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveCare">{{ __('vet.common.save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="next-dose" class="w-full max-w-md">
        <form wire:submit="saveNextDose" class="space-y-4">
            <flux:heading size="lg">{{ __('care.set_next') }}</flux:heading>
            <flux:switch wire:model.live="nextDoseNone" :label="__('care.no_follow_up')" />
            @if ($nextDoseNone)
                <flux:input wire:model="nextDoseReason" :label="__('care.reason')" />
            @else
                <flux:input wire:model="nextDoseDate" type="date" :label="__('care.next_due')" />
            @endif
            <flux:button type="submit" variant="primary">{{ __('vet.common.save') }}</flux:button>
        </form>
    </flux:modal>

    <flux:modal name="visit-upload" class="w-full max-w-md">
        <form wire:submit="uploadFile" class="space-y-4">
            <flux:heading size="lg">{{ __('records.upload.title') }}</flux:heading>
            <flux:input type="file" wire:model="file" :label="__('records.upload.file')" accept=".pdf,.jpg,.jpeg,.png,.heic,application/pdf,image/*" />
            <flux:select wire:model="fileType" :label="__('records.upload.type')">
                @foreach (AttachmentType::cases() as $type)
                    <flux:select.option :value="$type->value">{{ __('records.attachment_type.'.$type->value) }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="fileTitle" :label="__('records.upload.doc_title')" />
            <div class="flex justify-end"><flux:button type="submit" variant="primary">{{ __('records.upload.button') }}</flux:button></div>
        </form>
    </flux:modal>
</section>
