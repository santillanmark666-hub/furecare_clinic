<?php

namespace Database\Seeders;

use App\Enums\CareKind;
use App\Enums\Species;
use App\Models\VaccineProduct;
use Illuminate\Database\Seeder;

/**
 * Starter list of vaccines and preventive care products with generic names and
 * common intervals (SPEC 6.4). The clinic edits the list and the intervals in
 * Admin → Vaccine products; the vet always confirms the next due date.
 */
class VaccineProductSeeder extends Seeder
{
    /** name, species, kind, interval days */
    private const PRODUCTS = [
        ['DHPPiL (5-in-1) puppy series', 'DOG', 'VACCINE', 21],
        ['DHPPiL (5-in-1) booster', 'DOG', 'VACCINE', 365],
        ['Kennel cough (Bordetella)', 'DOG', 'VACCINE', 365],
        ['Anti-rabies', null, 'VACCINE', 365],
        ['FVRCP (3-in-1) kitten series', 'CAT', 'VACCINE', 21],
        ['FVRCP (3-in-1) booster', 'CAT', 'VACCINE', 365],
        ['FeLV', 'CAT', 'VACCINE', 365],
        ['Deworming, broad spectrum (pyrantel / praziquantel)', null, 'DEWORMING', 90],
        ['Deworming, puppy or kitten', null, 'DEWORMING', 14],
        ['Flea and tick chewable, monthly', 'DOG', 'FLEA_TICK', 30],
        ['Flea and tick chewable, 3-monthly', 'DOG', 'FLEA_TICK', 90],
        ['Flea spot-on, monthly', null, 'FLEA_TICK', 30],
    ];

    public function run(): void
    {
        foreach (self::PRODUCTS as [$name, $species, $kind, $days]) {
            VaccineProduct::query()->firstOrCreate(['name' => $name], [
                'species' => $species ? Species::from($species) : null,
                'kind' => CareKind::from($kind),
                'default_interval_days' => $days,
            ]);
        }
    }
}
