<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\ClinicSettings;
use Illuminate\Database\Seeder;

/** The main branch of Furcare Veterinary Clinic and Services, with default settings. Contact details are the clinic's public ones. */
class ClinicSeeder extends Seeder
{
    public function run(): void
    {
        $branch = Branch::query()->firstOrCreate(
            ['name' => 'Furcare Veterinary Clinic and Services'],
            [
                'address' => 'Jr. Borja Extension, Camaman',
                'phone' => '+639069428207',
                'email' => 'furcareveterinaryclinicmain@gmail.com',
                'active' => true,
            ],
        );

        ClinicSettings::query()->firstOrCreate(
            ['branch_id' => $branch->id],
            [
                'clinic_name' => 'Furcare Veterinary Clinic and Services',
                'address' => 'Jr. Borja Extension, Camaman',
                'contact_phone' => '+639069428207',
                'tin' => '000-000-000-000',
                'sms_sender_name' => 'FURCARE',
                'website_headline' => 'Caring for the pets who care for you.',
                'website_tagline' => 'Gentle, modern care for dogs and cats. Consultation, vaccination, deworming, surgeries, grooming, confinement, X-ray, fluoroscopy, boarding and supplies, with reminders sent to your phone so you never miss a dose.',
                'website_holiday_note' => 'Closed on public holidays. For emergencies, please call ahead.',
            ] + ClinicSettings::defaults(),
        );

        // Opening hours: placeholders until the clinic confirms its real hours in Settings, 1 = Monday … 7 = Sunday.
        foreach (range(1, 7) as $day) {
            BranchHour::query()->updateOrCreate(
                ['branch_id' => $branch->id, 'day_of_week' => $day],
                match (true) {
                    $day <= 5 => ['closed' => false, 'opens_at' => '08:00', 'closes_at' => '18:00', 'note' => null],
                    $day === 6 => ['closed' => false, 'opens_at' => '08:00', 'closes_at' => '15:00', 'note' => null],
                    default => ['closed' => true, 'opens_at' => null, 'closes_at' => null, 'note' => 'Call for emergencies'],
                },
            );
        }
    }
}
