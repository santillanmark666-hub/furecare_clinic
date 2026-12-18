<?php

namespace Database\Seeders;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\BookingRequestStatus;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\BookingRequest;
use App\Models\Branch;
use App\Models\Pet;
use App\Models\ServiceType;
use App\Models\User;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Milestone 2 demo data (fake only): a week of appointments for the demo vets,
 * a walk-in queue for today and three new online booking requests.
 */
class DemoAppointmentSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        mt_srand(2026);
        $branch = Branch::query()->oldest()->firstOrFail();
        $vets = User::query()->where('role', Role::VET)->orderBy('email')->get();
        $services = ServiceType::query()->where('active', true)->get();
        $pets = Pet::query()->where('status', 'ACTIVE')->with('owner')->inRandomOrder(2026)->get();

        if ($vets->isEmpty() || $pets->count() < 20) {
            return;
        }

        $today = CarbonImmutable::today();
        $petIndex = 0;
        $nextPet = function () use ($pets, &$petIndex): Pet {
            return $pets[$petIndex++ % $pets->count()];
        };

        // A week of booked appointments around today, one every 45–90 minutes per vet.
        foreach (range(-3, 5) as $offset) {
            $day = $today->addDays($offset);
            if ($day->isSunday()) {
                continue;
            }
            foreach ($vets as $vet) {
                $minute = 8 * 60 + 30 + mt_rand(0, 2) * 15;
                $end = $day->isSaturday() ? 14 * 60 : 17 * 60;
                while ($minute < $end) {
                    $pet = $nextPet();
                    $service = $services->random();
                    $status = match (true) {
                        $offset < 0 => mt_rand(1, 10) === 1 ? AppointmentStatus::NO_SHOW : AppointmentStatus::DONE,
                        $offset === 0 => AppointmentStatus::CONFIRMED,
                        default => mt_rand(0, 1) ? AppointmentStatus::CONFIRMED : AppointmentStatus::BOOKED,
                    };
                    Appointment::query()->create([
                        'branch_id' => $branch->id,
                        'vet_id' => $vet->id,
                        'owner_id' => $pet->owner_id,
                        'pet_id' => $pet->id,
                        'service_type_id' => $service->id,
                        'starts_at' => $day->addMinutes($minute),
                        'duration_minutes' => $service->default_duration_minutes ?: 30,
                        'source' => mt_rand(0, 3) ? AppointmentSource::PHONE : AppointmentSource::ONLINE,
                        'status' => $status,
                    ]);
                    $minute += (int) ($service->default_duration_minutes ?: 30) + mt_rand(1, 4) * 15;
                }
            }
        }

        // Today's walk-in queue: two waiting, one in consultation.
        foreach ([AppointmentStatus::IN_CONSULTATION, AppointmentStatus::CHECKED_IN, AppointmentStatus::CHECKED_IN] as $i => $status) {
            $pet = $nextPet();
            $vet = $vets[$i % $vets->count()];
            $appointment = Appointment::query()->create([
                'branch_id' => $branch->id,
                'vet_id' => $vet->id,
                'owner_id' => $pet->owner_id,
                'pet_id' => $pet->id,
                'starts_at' => now()->subMinutes(40 - $i * 10)->seconds(0),
                'duration_minutes' => 30,
                'source' => AppointmentSource::WALK_IN,
                'status' => $status,
                'queue_number' => $i + 1,
                'notes' => ['Limping since yesterday', 'Not eating', 'Ear scratching'][$i],
            ]);
            Visit::query()->create([
                'branch_id' => $branch->id,
                'pet_id' => $pet->id,
                'appointment_id' => $appointment->id,
                'vet_id' => $vet->id,
                'started_at' => $appointment->starts_at,
                'reason' => $appointment->notes,
                'status' => 'OPEN',
            ]);
        }

        // New online booking requests (fake people, unassigned +63 900 numbers).
        foreach ([
            ['Liza Manalo', '+639000009001', 'Mingming', 'CAT', 1, 'MORNING', 'First vaccine for a new kitten', true],
            ['Paolo Ramos', '+639000009002', 'Brownie', 'DOG', 2, 'AFTERNOON', 'Skin rash on the belly', false],
            ['Grace Soriano', '+639000009003', 'Kiwi', 'BIRD', 3, 'ANY', null, true],
        ] as [$name, $mobile, $petName, $species, $days, $time, $reason, $reminders]) {
            BookingRequest::query()->create([
                'branch_id' => $branch->id,
                'owner_name' => $name,
                'mobile' => $mobile,
                'email' => null,
                'pet_name' => $petName,
                'species' => $species,
                'preferred_date' => $today->addDays($days),
                'preferred_time' => $time,
                'reason' => $reason,
                'consent_data' => true,
                'consent_reminders' => $reminders,
                'status' => BookingRequestStatus::NEW,
            ]);
        }
    }
}
