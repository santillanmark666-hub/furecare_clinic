<?php

namespace Database\Seeders;

use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Enums\PetStatus;
use App\Enums\Role;
use App\Enums\Sex;
use App\Enums\Species;
use App\Models\ConsentRecord;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\User;
use App\Models\WeightRecord;
use Faker\Factory as FakerFactory;
use Faker\Generator;
use Illuminate\Database\Seeder;

/**
 * Fake owners and pets for trying Milestone 1 (SPEC 9: fake data only).
 * Mobiles use the unassigned +63 900 prefix, emails the reserved .test domain,
 * microchips start with zeros, and addresses are invented.
 */
class DemoOwnerSeeder extends Seeder
{
    public const OWNERS = 40;

    private const DOG_BREEDS = ['Aspin', 'Shih Tzu', 'Labrador Retriever', 'Golden Retriever', 'Pomeranian', 'Siberian Husky', 'Beagle', 'Chihuahua', 'Poodle', 'Dachshund'];

    private const CAT_BREEDS = ['Puspin', 'Persian', 'Siamese', 'British Shorthair', 'Maine Coon', 'Scottish Fold'];

    private const PET_NAMES = ['Bantay', 'Brownie', 'Choco', 'Mochi', 'Snow', 'Coco', 'Max', 'Bella', 'Luna', 'Kiko', 'Tisoy', 'Ming', 'Oreo', 'Pepper', 'Ginger', 'Bruno', 'Daisy', 'Toby', 'Mimi', 'Peanut', 'Blackie', 'Princess', 'Lucky', 'Simba'];

    private const FIRST_NAMES = ['Maria', 'Jose', 'Juan', 'Ana', 'Mark', 'Kristine', 'Paolo', 'Angelica', 'Carlo', 'Jasmine', 'Miguel', 'Patricia', 'Rafael', 'Camille', 'Joshua', 'Bea', 'Renz', 'Nicole', 'Jerome', 'Trisha', 'Marvin', 'Joy', 'Arnel', 'Grace'];

    private const LAST_NAMES = ['Santos', 'Reyes', 'Cruz', 'Bautista', 'Ocampo', 'Garcia', 'Mendoza', 'Torres', 'Villanueva', 'Ramos', 'Aquino', 'Castillo', 'Navarro', 'Dela Cruz', 'Flores', 'Gonzales', 'Lopez', 'Manalo', 'Pascual', 'Soriano'];

    private const STREETS = ['Sampaguita St.', 'Mabini St.', 'Rizal Ave.', 'Narra Rd.', 'Acacia Lane', 'Molave St.', 'Ilang-Ilang St.'];

    public function run(): void
    {
        $faker = FakerFactory::create('en_PH');
        $faker->seed(2026);

        $staffIds = User::query()->whereIn('role', [Role::VET, Role::FRONT_DESK])->pluck('id')->all();
        $microchip = 1;

        for ($i = 1; $i <= self::OWNERS; $i++) {
            $first = $faker->randomElement(self::FIRST_NAMES);
            $last = $faker->randomElement(self::LAST_NAMES);
            $hasEmail = $i % 3 !== 0;

            $owner = Owner::query()->create([
                'full_name' => "{$first} {$last}",
                'mobile' => sprintf('+63900%07d', 1000 + $i),
                'email' => $hasEmail ? mb_strtolower(preg_replace('/[^a-z]/i', '', $first).'.'.preg_replace('/[^a-z]/i', '', $last))."{$i}@example.test" : null,
                'address' => $faker->numberBetween(1, 250).' '.$faker->randomElement(self::STREETS).', Demo Village, Demo City',
                'preferred_channel' => $hasEmail && $i % 7 === 0 ? 'BOTH' : 'SMS',
                'secondary_contact_name' => $i % 4 === 0 ? $faker->randomElement(self::FIRST_NAMES).' '.$last : null,
                'secondary_contact_mobile' => $i % 4 === 0 ? sprintf('+63900%07d', 5000 + $i) : null,
                'notes' => $i % 9 === 0 ? 'Prefers afternoon appointments.' : null,
            ]);

            $since = now()->subDays($faker->numberBetween(30, 3 * 365));
            $this->consent($owner, ConsentType::DATA_PROCESSING, true, $since, $staffIds, $faker);
            // Most owners allow reminders; a few never did and one withdrew.
            $this->consent($owner, ConsentType::REMINDERS, $i % 6 !== 0, $since, $staffIds, $faker);
            if ($i === 12) {
                $this->consent($owner, ConsentType::REMINDERS, false, now()->subDays(10), $staffIds, $faker);
            }

            $petCount = $i % 5 === 0 ? 3 : ($i % 2 === 0 ? 2 : 1);
            for ($p = 0; $p < $petCount; $p++) {
                $species = $faker->randomElement([Species::DOG, Species::DOG, Species::DOG, Species::CAT, Species::CAT, Species::RABBIT]);
                $born = now()->subDays($faker->numberBetween(60, 14 * 365));

                $pet = Pet::query()->create([
                    'owner_id' => $owner->id,
                    'name' => $faker->randomElement(self::PET_NAMES),
                    'species' => $species,
                    'breed' => match ($species) {
                        Species::DOG => $faker->randomElement(self::DOG_BREEDS),
                        Species::CAT => $faker->randomElement(self::CAT_BREEDS),
                        default => 'Mixed',
                    },
                    'sex' => $faker->randomElement([Sex::MALE, Sex::FEMALE]),
                    'neutered' => $faker->boolean(55),
                    'date_of_birth' => $born->toDateString(),
                    'date_of_birth_estimated' => $faker->boolean(25),
                    'colour_markings' => $faker->randomElement(['Brown', 'Black and white', 'White', 'Tricolour', 'Cream', 'Grey tabby', 'Orange']),
                    'microchip_number' => $faker->boolean(40) ? sprintf('000000000%06d', $microchip++) : null,
                    'alerts' => $i % 8 === 0 && $p === 0 ? 'Aggressive when handled; muzzle needed.' : null,
                    'allergies' => $i % 10 === 0 && $p === 0 ? 'Penicillin' : null,
                    'status' => $i % 13 === 0 && $p === 1 ? PetStatus::DECEASED : PetStatus::ACTIVE,
                    'status_date' => $i % 13 === 0 && $p === 1 ? now()->subMonths(2)->toDateString() : null,
                ]);

                $this->weights($pet, $species, $born, $staffIds, $faker);
            }
        }
    }

    /** @param list<string> $staffIds */
    private function consent(Owner $owner, ConsentType $type, bool $given, \DateTimeInterface $at, array $staffIds, Generator $faker): void
    {
        ConsentRecord::query()->create([
            'owner_id' => $owner->id,
            'type' => $type,
            'given' => $given,
            'recorded_at' => $at,
            'recorded_by_id' => $staffIds === [] ? null : $faker->randomElement($staffIds),
            'method' => $faker->randomElement([ConsentMethod::PAPER_FORM, ConsentMethod::VERBAL]),
        ]);
    }

    /** @param list<string> $staffIds */
    private function weights(Pet $pet, Species $species, \DateTimeInterface $born, array $staffIds, Generator $faker): void
    {
        $adult = match ($species) {
            Species::DOG => $faker->randomFloat(1, 4, 32),
            Species::CAT => $faker->randomFloat(1, 3, 6),
            default => $faker->randomFloat(1, 1.2, 2.5),
        };

        $count = $faker->numberBetween(2, 8);
        for ($n = $count; $n >= 1; $n--) {
            $at = now()->subDays($n * $faker->numberBetween(25, 70));
            if ($at < $born) {
                continue;
            }
            WeightRecord::query()->create([
                'pet_id' => $pet->id,
                'recorded_at' => $at,
                'weight_kg' => round($adult * $faker->randomFloat(3, 0.9, 1.05), 2),
                'recorded_by_id' => $staffIds === [] ? null : $faker->randomElement($staffIds),
            ]);
        }
    }
}
