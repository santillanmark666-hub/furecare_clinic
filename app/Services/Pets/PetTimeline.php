<?php

namespace App\Services\Pets;

use App\Enums\AbnormalFlag;
use App\Enums\AttachmentType;
use App\Models\Attachment;
use App\Models\CareRecord;
use App\Models\LabPanel;
use App\Models\Pet;
use App\Models\Prescription;
use App\Models\User;
use App\Models\Visit;
use App\Services\Inventory\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The pet's medical timeline (SPEC 6.3): visits, vaccinations and other care,
 * prescriptions, lab panels and attachments, newest first, filterable by type.
 * Front desk sees the visit reason but not the notes or diagnoses (SPEC 4).
 */
final class PetTimeline
{
    public const TYPES = ['visit', 'care', 'prescription', 'lab', 'file'];

    /**
     * @return Collection<int, array{type: string, id: string, date: CarbonImmutable, title: string, detail: string|null, badge: string|null, badgeColor: string, model: mixed, href: string|null}>
     */
    public function for(Pet $pet, User $user, ?string $type = null, int $limit = 100, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): Collection
    {
        $wants = fn (string $t) => $type === null || $type === '' || $type === $t;
        $entries = collect();
        $from = $from?->startOfDay();
        $to = $to?->endOfDay();
        $range = fn (string $column) => function ($q) use ($column, $from, $to): void {
            $q->when($from, fn ($w) => $w->where($column, '>=', $from))->when($to, fn ($w) => $w->where($column, '<=', $to));
        };

        if ($wants('visit') && $user->can('visits.view-reason')) {
            $full = $user->can('visits.view-notes');
            $pet->visits()->with(['vet', 'diagnoses'])->tap($range('started_at'))->latest('started_at')->limit($limit)->get()
                ->each(function (Visit $v) use ($entries, $full): void {
                    $entries->push($this->entry('visit', $v->id, $v->started_at, $v->reason ?: __('records.visit'),
                        trim(($v->vet->name ?? '').($full && $v->diagnoses->isNotEmpty() ? ' · '.$v->diagnoses->pluck('text')->implode(', ') : ''), ' ·'),
                        __('records.visit_status.'.$v->status->value), $v->status->value === 'OPEN' ? 'amber' : 'zinc', $v));
                });
        }

        if ($wants('care') && $user->can('care.view')) {
            $pet->careRecords()->with('vaccineProduct')->tap($range('given_at'))->latest('given_at')->limit($limit)->get()
                ->each(function (CareRecord $c) use ($entries): void {
                    $entries->push($this->entry('care', $c->id, $c->given_at, $c->vaccineProduct->name ?? __('records.care_kind.'.$c->kind->value),
                        $c->lot_number ? __('records.lot', ['lot' => $c->lot_number]) : null, __('records.care_kind.'.$c->kind->value), 'green', $c));
                });
        }

        if ($wants('prescription') && $user->can('prescriptions.view')) {
            $pet->prescriptions()->with('item')->tap($range('prescriptions.created_at'))->latest()->limit($limit)->get()
                ->each(function (Prescription $p) use ($entries): void {
                    $detail = Stock::fmt((string) $p->dose).' '.$p->dose_unit.' · '.$p->frequency
                        .($p->duration_days ? ' · '.__('inventory.rx.for_days', ['days' => $p->duration_days]) : '')
                        .' · '.__('inventory.rx.quantity').': '.Stock::fmt((string) $p->quantity).' '.($p->item->unit ?? '');
                    $entries->push($this->entry('prescription', $p->id, CarbonImmutable::parse($p->getAttribute('created_at')), $p->item->name ?? __('records.prescription'),
                        $detail, $p->dispensed_at ? __('records.rx_dispensed') : __('records.rx_not_dispensed'), $p->dispensed_at ? 'green' : 'amber', $p));
                });
        }

        if ($wants('lab') && $user->can('labs.view')) {
            $pet->labPanels()->with(['template', 'results'])->tap($range('result_date'))->latest('result_date')->limit($limit)->get()
                ->each(function (LabPanel $l) use ($entries): void {
                    $abnormal = $l->results->filter(fn ($r) => in_array($r->abnormal, [AbnormalFlag::LOW, AbnormalFlag::HIGH], true))->count();
                    $entries->push($this->entry('lab', $l->id, $l->result_date, $l->template->name ?? __('records.lab'),
                        trans_choice('records.lab_summary', $abnormal, ['count' => $abnormal, 'total' => $l->results->count()]),
                        $abnormal > 0 ? __('records.abnormal') : __('records.types.lab'), $abnormal > 0 ? 'red' : 'violet', $l));
                });
        }

        // Files: a "Lab report" upload is listed under Lab results, every other file under Files.
        if (($wants('file') || $wants('lab')) && $user->can('viewAny', Attachment::class)) {
            $pet->attachments()->tap($range('document_date'))->latest('document_date')->limit($limit)->get()
                ->each(function (Attachment $a) use ($entries, $wants): void {
                    $kind = $a->type === AttachmentType::LAB_REPORT ? 'lab' : 'file';
                    if (! $wants($kind)) {
                        return;
                    }
                    $entries->push($this->entry($kind, $a->id, $a->document_date ?? CarbonImmutable::now(), $a->title,
                        $a->file_name, __('records.attachment_type.'.$a->type->value), $kind === 'lab' ? 'violet' : 'zinc', $a));
                });
        }

        return $entries->sortByDesc(fn ($e) => $e['date']->format('YmdHis').$e['id'])->values()->take($limit);
    }

    /**
     * The "All pets" view (SPEC 6.2): every pet's entries merged, newest first, each with the pet's name.
     *
     * @param  iterable<Pet>  $pets
     * @return Collection<int, array<string, mixed>>
     */
    public function forPets(iterable $pets, User $user, ?string $type = null, int $limit = 100, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): Collection
    {
        $all = collect();
        foreach ($pets as $pet) {
            $all = $all->merge($this->for($pet, $user, $type, $limit, $from, $to)->map(fn (array $e) => $e + ['pet' => $pet->name]));
        }

        return $all->sortByDesc(fn ($e) => $e['date']->format('YmdHis').$e['id'])->values()->take($limit);
    }

    /** @return array{type: string, id: string, date: CarbonImmutable, title: string, detail: string|null, badge: string|null, badgeColor: string, model: mixed, href: string|null} */
    private function entry(string $type, string $id, mixed $date, string $title, ?string $detail, ?string $badge, string $color, mixed $model): array
    {
        return [
            'type' => $type,
            'id' => $id,
            'date' => CarbonImmutable::parse($date),
            'title' => $title,
            'detail' => $detail ?: null,
            'badge' => $badge,
            'badgeColor' => $color,
            'model' => $model,
            'href' => match ($type) {
                'visit' => route('visits.show', $id),
                'lab' => $model instanceof Attachment ? route('attachments.show', $id) : ($model instanceof LabPanel && $model->visit_id ? route('visits.show', $model->visit_id) : null),
                'care' => $model instanceof CareRecord && $model->visit_id ? route('visits.show', $model->visit_id) : null,
                'prescription' => $model instanceof Prescription && $model->visit_id ? route('visits.show', $model->visit_id) : null,
                'file' => route('attachments.show', $id),
                default => null,
            },
        ];
    }
}
