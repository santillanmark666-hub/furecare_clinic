<?php

namespace App\Services\Labs;

use App\Enums\AccessAction;
use App\Models\LabPanel;
use App\Models\LabPanelTemplate;
use App\Models\LabResult;
use App\Models\Pet;
use App\Models\Visit;
use App\Services\AccessLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Lab panel entry from a template (SPEC 6.3). The template's reference ranges are
 * copied onto each result when it is saved, so changing a range later never
 * changes the flags on results already recorded.
 */
final class LabEntry
{
    public function __construct(private readonly AccessLogger $accessLog) {}

    /**
     * @param  array<string, string|null>  $values  analyte name => value as typed
     */
    public function create(Pet $pet, LabPanelTemplate $template, CarbonInterface $resultDate, array $values, ?Visit $visit = null, ?string $notes = null): LabPanel
    {
        if ($visit !== null && $visit->pet_id !== $pet->id) {
            throw new InvalidArgumentException('The visit belongs to another pet.');
        }

        return DB::transaction(function () use ($pet, $template, $resultDate, $values, $visit, $notes): LabPanel {
            $panel = LabPanel::query()->create([
                'visit_id' => $visit?->id,
                'pet_id' => $pet->id,
                'template_id' => $template->id,
                'result_date' => $resultDate->toDateString(),
                'notes' => $notes,
                'entered_by_id' => auth()->id(),
            ]);

            $this->writeResults($panel, $template, $values);
            $this->accessLog->log(AccessAction::CREATE, $panel, ownerId: $pet->owner_id, details: ['template' => $template->name]);

            return $panel;
        });
    }

    /** @param  array<string, string|null>  $values */
    public function update(LabPanel $panel, array $values, ?string $notes): void
    {
        $template = $panel->template ?? throw new InvalidArgumentException('This panel has no template.');

        DB::transaction(function () use ($panel, $template, $values, $notes): void {
            $panel->results()->delete();
            $panel->forceFill(['notes' => $notes])->save();
            $this->writeResults($panel, $template, $values);
        });

        $this->accessLog->log(AccessAction::UPDATE, $panel, ownerId: $panel->pet->owner_id);
    }

    /**
     * The template's analytes in display order.
     *
     * @return list<array{name: string, unit: string, referenceLow: float|null, referenceHigh: float|null}>
     */
    public static function analytes(LabPanelTemplate $template): array
    {
        $analytes = collect((array) $template->analytes)
            ->sortBy(fn ($a) => (int) ($a['displayOrder'] ?? 0))
            ->map(fn ($a) => [
                'name' => (string) $a['name'],
                'unit' => (string) ($a['unit'] ?? ''),
                'referenceLow' => isset($a['referenceLow']) && $a['referenceLow'] !== '' ? (float) $a['referenceLow'] : null,
                'referenceHigh' => isset($a['referenceHigh']) && $a['referenceHigh'] !== '' ? (float) $a['referenceHigh'] : null,
            ]);

        return array_values($analytes->all());
    }

    /** @param  array<string, string|null>  $values */
    private function writeResults(LabPanel $panel, LabPanelTemplate $template, array $values): void
    {
        foreach (self::analytes($template) as $analyte) {
            $value = trim((string) ($values[$analyte['name']] ?? ''));
            if ($value === '') {
                continue;
            }

            LabResult::query()->create([
                'panel_id' => $panel->id,
                'visit_id' => $panel->visit_id,
                'test_name' => $analyte['name'],
                'value' => mb_substr($value, 0, 50),
                'unit' => $analyte['unit'] ?: null,
                'reference_low' => $analyte['referenceLow'],
                'reference_high' => $analyte['referenceHigh'],
                'abnormal' => LabFlags::flag($value, $analyte['referenceLow'], $analyte['referenceHigh']),
            ]);
        }
    }
}
