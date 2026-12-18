<?php

namespace App\Services\Pets;

use App\Enums\CareKind;
use App\Models\CareRecord;
use App\Models\Pet;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Vaccine status and next dose due for a pet (SPEC 6.1, 6.2), from its care records.
 * For each product only the latest dose counts: an older dose's due date is
 * settled once a newer dose of the same product was given.
 */
final class CareStatus
{
    public const UP_TO_DATE = 'up_to_date';

    public const DUE_SOON = 'due_soon';

    public const OVERDUE = 'overdue';

    public const NONE = 'none';

    /** A dose due within this many days counts as "due soon". */
    public const DUE_SOON_DAYS = 14;

    /**
     * @param  Collection<int, CareRecord>  $records
     */
    private function __construct(
        public readonly string $vaccineStatus,
        public readonly ?CarbonInterface $nextDueDate,
        public readonly ?string $nextDueName,
        public readonly bool $anyOverdue,
        private readonly Collection $records,
    ) {}

    public static function for(Pet $pet, ?CarbonInterface $today = null): self
    {
        $today = CarbonImmutable::parse(($today ?? now())->toDateString());

        /** @var Collection<int, CareRecord> $records */
        $records = $pet->relationLoaded('careRecords')
            ? $pet->careRecords
            : $pet->careRecords()->with('vaccineProduct')->get();

        // Latest dose per product (or per kind when no product is linked).
        $latest = $records
            ->sortByDesc(fn (CareRecord $r) => $r->given_at->toDateString().'|'.$r->getKey()) // ULIDs sort by creation time
            ->unique(fn (CareRecord $r) => $r->vaccine_product_id ?? 'kind:'.$r->kind->value)
            ->values();

        $open = $latest->filter(fn (CareRecord $r) => ! $r->no_follow_up && $r->next_due_date !== null);

        $vaccines = $open->filter(fn (CareRecord $r) => $r->kind === CareKind::VACCINE);
        $vaccineStatus = match (true) {
            $latest->where('kind', CareKind::VACCINE)->isEmpty() => self::NONE,
            $vaccines->contains(fn (CareRecord $r) => $r->next_due_date->lt($today)) => self::OVERDUE,
            $vaccines->contains(fn (CareRecord $r) => $r->next_due_date->lte($today->addDays(self::DUE_SOON_DAYS))) => self::DUE_SOON,
            default => self::UP_TO_DATE,
        };

        $next = $open->sortBy(fn (CareRecord $r) => $r->next_due_date->toDateString())->first();

        return new self(
            $vaccineStatus,
            $next?->next_due_date,
            $next ? ($next->vaccineProduct->name ?? __('owners.care_kinds.'.$next->kind->value)) : null,
            $open->contains(fn (CareRecord $r) => $r->next_due_date->lt($today)),
            $latest,
        );
    }

    /** @return Collection<int, CareRecord> */
    public function latestRecords(): Collection
    {
        return $this->records;
    }

    public function badgeColor(): string
    {
        return match ($this->vaccineStatus) {
            self::OVERDUE => 'red',
            self::DUE_SOON => 'amber',
            self::UP_TO_DATE => 'green',
            default => 'zinc',
        };
    }
}
