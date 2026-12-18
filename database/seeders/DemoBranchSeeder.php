<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Branch;
use App\Models\ClinicSettings;
use App\Models\InventoryItem;
use App\Models\StockBatch;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * The other two Furcare branches, with a little demo stock at the first, and two staff who can work in both branches, so the
 * branch switcher and stock transfers can be tried straight away. Sign in as admin@example.test or
 * vet2@example.test and use "Working in" in the sidebar.
 */
class DemoBranchSeeder extends Seeder
{
    public function run(): void
    {
        $main = Branch::query()->orderBy('created_at')->firstOrFail();

        // The two other branches (public contact details from the clinic's own posters).
        $branches = collect([
            ['Furcare Veterinary Clinic and Services – Tagoloan', 'Door #2, Buenvenido Building, Zone 11, Poblacion, Tagoloan', '+639754167314'],
            ['Furcare Veterinary Clinic and Services – Canitoan', 'Mauricia N. Roa St., Canitoan', '+639102008559'],
        ])->map(function (array $b): Branch {
            $branch = Branch::query()->firstOrCreate(['name' => $b[0]], ['address' => $b[1], 'phone' => $b[2], 'email' => null, 'active' => true]);
            ClinicSettings::query()->firstOrCreate(['branch_id' => $branch->id], ['clinic_name' => $branch->name, 'address' => $b[1], 'contact_phone' => $b[2]] + ClinicSettings::defaults());

            return $branch;
        });
        $north = $branches->first();

        // Same stock list, smaller quantities, so there is something to transfer both ways.
        InventoryItem::query()->where('branch_id', $main->id)->where('is_controlled', false)->orderBy('name')->limit(6)->get()->each(function (InventoryItem $item) use ($north): void {
            $copy = InventoryItem::query()->firstOrCreate(
                ['branch_id' => $north->id, 'name' => $item->name, 'unit' => $item->unit, 'category' => $item->category],
                $item->only(['strength_value', 'strength_unit', 'cost_price', 'selling_price', 'supplier']) + ['reorder_level' => 5, 'active' => true, 'is_controlled' => false],
            );
            if (! $copy->wasRecentlyCreated) {
                return;
            }
            StockBatch::query()->create(['item_id' => $copy->id, 'lot_number' => 'N-'.strtoupper(substr($item->id, -5)), 'expiry_date' => now()->addMonths(14)->toDateString(),
                'quantity_on_hand' => 12, 'received_at' => now()->subWeeks(3), 'cost_price' => $item->cost_price]);
        });

        $both = $branches->pluck('id')->prepend($main->id)->all();
        User::query()->whereIn('email', ['admin@example.test', 'vet2@example.test'])->get()->each(
            fn (User $u) => $u->forceFill(['branch_ids' => $both])->save(),
        );
        User::query()->where('role', Role::ADMIN)->where('email', '!=', 'admin@example.test')->get()->each(fn (User $u) => $u->forceFill(['branch_ids' => $both])->save());
    }
}
