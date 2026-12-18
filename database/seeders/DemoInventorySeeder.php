<?php

namespace Database\Seeders;

use App\Enums\InventoryCategory;
use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Models\InventoryItem;
use App\Models\User;
use App\Models\VaccineProduct;
use App\Models\Visit;
use App\Services\Inventory\Stock;
use App\Services\Prescriptions\Prescriptions;
use App\Support\CurrentClinic;
use Illuminate\Database\Seeder;

/**
 * Milestone 5 demo data (fake only, never in production): stock items with batches,
 * one item below its reorder level, batches expiring soon and one expired, two
 * controlled items, and prescriptions on past visits, most of them dispensed.
 * Dose ranges here are SAMPLE numbers for trying the app, not clinical guidance.
 */
class DemoInventorySeeder extends Seeder
{
    /** name, category, unit, strength, strength unit, dose min, dose max, cost, price, reorder, controlled, [qty, expires in days][] */
    private const ITEMS = [
        ['Amoxicillin 250 mg tablet', 'DRUG', 'tablet', 250, 'mg/tablet', 10, 20, 800, 2500, 50, false, [[300, 400], [80, 45]]],
        ['Cefalexin 500 mg capsule', 'DRUG', 'capsule', 500, 'mg/capsule', 15, 30, 1200, 3500, 40, false, [[90, 300]]],
        ['Metronidazole 250 mg tablet', 'DRUG', 'tablet', 250, 'mg/tablet', 10, 15, 600, 2000, 40, false, [[200, 500]]],
        ['Meloxicam 1.5 mg/ml oral suspension', 'DRUG', 'ml', 1.5, 'mg/ml', 0.1, 0.1, 900, 2500, 100, false, [[500, 200], [100, -10]]],
        ['Prednisolone 5 mg tablet', 'DRUG', 'tablet', 5, 'mg/tablet', 0.5, 1, 300, 1200, 60, false, [[400, 365]]],
        ['Maropitant 10 mg/ml injection', 'DRUG', 'ml', 10, 'mg/ml', 1, 1, 9000, 25000, 10, false, [[20, 30]]],
        ['Tramadol 50 mg tablet', 'DRUG', 'tablet', 50, 'mg/tablet', 2, 5, 700, 2500, 30, true, [[120, 240]]],
        ['Ketamine 100 mg/ml injection', 'DRUG', 'ml', 100, 'mg/ml', 5, 10, 15000, 40000, 5, true, [[30, 180]]],
        ['DHPPiL vaccine (dog)', 'VACCINE', 'vial', null, null, null, null, 35000, 90000, 20, false, [[60, 120]]],
        ['Anti-rabies vaccine', 'VACCINE', 'vial', null, null, null, null, 15000, 45000, 20, false, [[80, 200]]],
        ['FVRCP vaccine (cat)', 'VACCINE', 'vial', null, null, null, null, 40000, 95000, 15, false, [[12, 50]]],
        ['Dog kibble, adult 2 kg', 'FOOD', 'bag', null, null, null, null, 45000, 65000, 5, false, [[14, 240]]],
        ['Elizabethan collar, medium', 'SUPPLY', 'piece', null, null, null, null, 8000, 25000, 5, false, [[3, null]]],
        ['Syringe 3 ml', 'SUPPLY', 'piece', null, null, null, null, 500, 1500, 200, false, [[1000, 900]]],
    ];

    /** Vaccine product → stock item */
    private const LINKS = [
        'DHPPiL (5-in-1) booster' => 'DHPPiL vaccine (dog)',
        'DHPPiL (5-in-1) puppy series' => 'DHPPiL vaccine (dog)',
        'Anti-rabies' => 'Anti-rabies vaccine',
        'FVRCP (3-in-1) booster' => 'FVRCP vaccine (cat)',
        'FVRCP (3-in-1) kitten series' => 'FVRCP vaccine (cat)',
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        mt_srand(5);
        $admin = User::query()->where('role', Role::ADMIN)->orderBy('email')->first();
        $frontDesk = User::query()->where('role', Role::FRONT_DESK)->orderBy('email')->first();
        $branchId = app(CurrentClinic::class)->branch()->id;
        $stock = app(Stock::class);

        $items = [];
        foreach (self::ITEMS as [$name, $cat, $unit, $strength, $strengthUnit, $min, $max, $cost, $price, $reorder, $controlled, $batches]) {
            $item = InventoryItem::query()->create([
                'branch_id' => $branchId, 'name' => $name, 'category' => InventoryCategory::from($cat), 'unit' => $unit,
                'strength_value' => $strength, 'strength_unit' => $strengthUnit,
                'dose_mg_per_kg_min' => $min, 'dose_mg_per_kg_max' => $max,
                'cost_price' => $cost, 'selling_price' => $price, 'reorder_level' => $reorder,
                'supplier' => 'Demo Vet Supplies', 'is_controlled' => $controlled,
            ]);
            foreach ($batches as $n => [$qty, $expiresIn]) {
                $stock->receive($item, (string) $qty, 'DEMO-'.strtoupper(substr(md5($name.$n), 0, 6)),
                    $expiresIn === null ? null : today()->addDays($expiresIn)->toDateString(), $cost, $admin);
            }
            $items[$name] = $item;
        }

        foreach (self::LINKS as $product => $itemName) {
            VaccineProduct::query()->where('name', $product)->update(['inventory_item_id' => $items[$itemName]->id]);
        }

        // Prescriptions on signed visits; most dispensed by front desk.
        $drugs = collect($items)->filter(fn (InventoryItem $i) => $i->category === InventoryCategory::DRUG && ! $i->is_controlled && ! str_contains($i->name, 'injection'))->values();
        $rx = app(Prescriptions::class);
        Visit::query()->with(['pet', 'vet'])->where('status', VisitStatus::SIGNED)->orderBy('started_at')->limit(30)->get()
            ->each(function (Visit $visit, int $n) use ($drugs, $rx, $frontDesk, $items, $stock): void {
                $drug = $drugs[$n % $drugs->count()];
                $prescription = $rx->prescribe($visit, [
                    'item_id' => $drug->id,
                    'dose' => (string) max(1, round((float) $drug->strength_value * (1 + $n % 2), 2)),
                    'dose_unit' => 'mg',
                    'frequency' => 'Twice a day (BID)',
                    'route' => 'Oral',
                    'duration_days' => 5 + $n % 3,
                    'quantity' => (string) (10 + 2 * ($n % 3)),
                    'instructions' => 'Give with food. Finish the whole course.',
                ], $visit->vet);
                if ($n % 5 !== 0 && $frontDesk) {
                    $rx->dispense($prescription, $frontDesk);
                }
                // A few controlled uses for the log.
                if ($n % 7 === 0) {
                    $stock->dispense($items['Tramadol 50 mg tablet'], '6', $visit->pet, $visit, reason: 'Post-op pain (demo)', actor: $visit->vet);
                }
                if ($n % 10 === 0) {
                    $stock->dispense($items['Ketamine 100 mg/ml injection'], '0.5', $visit->pet, $visit, reason: 'Sedation (demo)', actor: $visit->vet);
                }
            });

        // Make one item fall below its reorder level.
        $cef = $items['Cefalexin 500 mg capsule'];
        $stock->adjust($cef->batches()->firstOrFail(), '-5', 'Damaged packaging (demo)', $admin);
    }
}
