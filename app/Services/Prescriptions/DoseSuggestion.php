<?php

namespace App\Services\Prescriptions;

use App\Models\InventoryItem;
use App\Models\Pet;
use App\Models\WeightRecord;
use Carbon\CarbonImmutable;

/**
 * Suggested dose = latest weight × mg per kg (SPEC 6.6), shown with the weight used
 * and its date, and a warning when that weight is older than 30 days. A suggestion
 * only: the vet types or confirms the dose; nothing is filled in or saved for them.
 */
final class DoseSuggestion
{
    public const STALE_DAYS = 30;

    public function __construct(
        public readonly ?string $weightKg,
        public readonly ?CarbonImmutable $weighedAt,
        public readonly bool $stale,
        public readonly ?string $minMg,
        public readonly ?string $maxMg,
        public readonly ?string $minUnits,
        public readonly ?string $maxUnits,
        public readonly ?string $unit,
    ) {}

    public static function for(InventoryItem $item, Pet $pet): self
    {
        /** @var WeightRecord|null $weight */
        $weight = WeightRecord::query()->where('pet_id', $pet->id)->latest('recorded_at')->first();
        $kg = $weight ? (string) $weight->weight_kg : null;
        $at = $weight ? CarbonImmutable::parse($weight->recorded_at) : null;
        $stale = $at === null || $at->lt(CarbonImmutable::now()->subDays(self::STALE_DAYS));

        $min = $kg !== null && $item->dose_mg_per_kg_min !== null ? bcmul($kg, (string) $item->dose_mg_per_kg_min, 4) : null;
        $max = $kg !== null && $item->dose_mg_per_kg_max !== null ? bcmul($kg, (string) $item->dose_mg_per_kg_max, 4) : $min;
        $min ??= $max;

        // Units per dose only when the strength is in mg per unit (tablet, ml, capsule).
        $strength = $item->strength_value !== null && bccomp((string) $item->strength_value, '0', 4) > 0
            && str_starts_with(strtolower((string) $item->strength_unit), 'mg') ? (string) $item->strength_value : null;

        return new self(
            $kg,
            $at,
            $stale,
            $min !== null ? self::round($min, 2) : null,
            $max !== null ? self::round($max, 2) : null,
            $min !== null && $strength ? self::round(bcdiv($min, $strength, 4), 2) : null,
            $max !== null && $strength ? self::round(bcdiv($max, $strength, 4), 2) : null,
            $item->unit,
        );
    }

    public function hasRange(): bool
    {
        return $this->minMg !== null;
    }

    private static function round(string $value, int $places): string
    {
        $r = number_format(round((float) $value, $places), $places, '.', '');

        return str_contains($r, '.') ? rtrim(rtrim($r, '0'), '.') : $r;
    }
}
