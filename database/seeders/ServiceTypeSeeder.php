<?php

namespace Database\Seeders;

use App\Enums\ServiceCategory;
use App\Models\ServiceType;
use Illuminate\Database\Seeder;

/**
 * Default services (SPEC 3.5). Grooming and boarding exist but are inactive. Prices are examples in centavos.
 * Services with a website position (last column) appear on the public landing page in that order.
 */
class ServiceTypeSeeder extends Seeder
{
    public function run(): void
    {
        // The ten services the clinic offers, in the order shown on the website (last column). Prices are examples
        // in centavos and the clinic sets its own in the billing settings; 0 means "price set at the visit".
        $services = [
            ['Consultation', ServiceCategory::CONSULT, 30, 50000, true, 'Check-ups, illness visits and follow-ups with our veterinarians.', 1],
            ['Deworming', ServiceCategory::DEWORMING, 15, 0, true, 'Regular deworming on a schedule that fits your pet\'s age and lifestyle.', 2],
            ['Vaccination', ServiceCategory::VACCINE, 15, 0, true, 'Puppy and kitten series, boosters and anti-rabies, with reminders when the next dose is due.', 3],
            ['Surgeries', ServiceCategory::SURGERY, 90, 350000, true, 'Spay, neuter and other procedures with careful monitoring before, during and after.', 4],
            ['Grooming', ServiceCategory::GROOMING, 60, 60000, true, 'Baths, haircuts and nail care to keep your pet clean and comfortable.', 5],
            ['Confinement', ServiceCategory::OTHER, 0, 80000, true, 'Overnight and extended care for pets that need monitoring and treatment (per day).', 6],
            ['X-ray', ServiceCategory::LAB, 20, 90000, true, 'Digital imaging to look at bones, the chest and the abdomen.', 7],
            ['Fluoroscopy', ServiceCategory::LAB, 30, 150000, true, 'Moving X-ray images for a closer look at how organs and joints work.', 8],
            ['Boarding', ServiceCategory::BOARDING, 0, 50000, true, 'A safe, clean place for your pet to stay while you are away (per day).', 9],
            ['Supplies', ServiceCategory::OTHER, 0, 0, true, 'Pet food, medicines, accessories and other supplies.', 10],
            // Kept for billing and records, not shown on the website.
            ['Follow-up consultation', ServiceCategory::CONSULT, 15, 30000, true, null, null],
            ['Flea and tick treatment', ServiceCategory::PARASITE, 15, 0, true, null, null],
            ['In-house lab test', ServiceCategory::LAB, 20, 0, true, null, null],
        ];
        foreach ($services as [$name, $category, $minutes, $price, $active, $description, $websiteSort]) {
            ServiceType::query()->updateOrCreate(['name' => $name], [
                'category' => $category,
                'default_duration_minutes' => $minutes,
                'price' => $price,
                'active' => $active,
                'public_description' => $description,
                'show_on_website' => $websiteSort !== null,
                'website_sort' => $websiteSort ?? 0,
            ]);
        }
    }
}
