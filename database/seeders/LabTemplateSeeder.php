<?php

namespace Database\Seeders;

use App\Enums\Species;
use App\Models\LabPanelTemplate;
use Illuminate\Database\Seeder;

/**
 * Lab panel templates (SPEC section 5): analyte names and units only. Reference ranges
 * are entered by the clinic per species in Settings → Lab templates, never hardcoded.
 * Safe to run in production: it only adds templates that do not exist yet.
 */
class LabTemplateSeeder extends Seeder
{
    /** @var array<string, list<array{0: string, 1: string}>> */
    public const PANELS = [
        'CBC' => [
            ['RBC', '10^12/L'], ['Hemoglobin', 'g/L'], ['Hematocrit', '%'], ['MCV', 'fL'], ['MCH', 'pg'], ['MCHC', 'g/L'],
            ['RDW', '%'], ['Reticulocytes', '10^9/L'], ['WBC', '10^9/L'], ['Neutrophils', '10^9/L'], ['Lymphocytes', '10^9/L'],
            ['Monocytes', '10^9/L'], ['Eosinophils', '10^9/L'], ['Basophils', '10^9/L'], ['Platelets', '10^9/L'],
        ],
        'Blood chemistry' => [
            ['Glucose', 'mmol/L'], ['BUN', 'mmol/L'], ['Creatinine', 'µmol/L'], ['SDMA', 'µg/dL'], ['ALT', 'U/L'], ['ALP', 'U/L'],
            ['GGT', 'U/L'], ['Total bilirubin', 'µmol/L'], ['Total protein', 'g/L'], ['Albumin', 'g/L'], ['Globulin', 'g/L'],
            ['Cholesterol', 'mmol/L'], ['Calcium', 'mmol/L'], ['Phosphorus', 'mmol/L'], ['Sodium', 'mmol/L'], ['Potassium', 'mmol/L'], ['Chloride', 'mmol/L'],
        ],
        'Urinalysis' => [
            ['Color', ''], ['Clarity', ''], ['Specific gravity', ''], ['pH', ''], ['Protein', ''], ['Glucose', ''], ['Ketones', ''],
            ['Bilirubin', ''], ['Blood', ''], ['WBC (sediment)', '/hpf'], ['RBC (sediment)', '/hpf'], ['Crystals', ''], ['Bacteria', ''], ['Casts', '/lpf'],
        ],
    ];

    public function run(): void
    {
        foreach ([Species::DOG, Species::CAT] as $species) {
            foreach (self::PANELS as $name => $analytes) {
                LabPanelTemplate::query()->firstOrCreate(
                    ['name' => $name, 'species' => $species],
                    [
                        'active' => true,
                        'analytes' => array_map(fn (array $a, int $i) => [
                            'name' => $a[0],
                            'unit' => $a[1],
                            'referenceLow' => null,
                            'referenceHigh' => null,
                            'displayOrder' => $i + 1,
                        ], $analytes, array_keys($analytes)),
                    ],
                );
            }
        }
    }
}
