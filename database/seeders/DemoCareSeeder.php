<?php

namespace Database\Seeders;

use App\Enums\CareKind;
use App\Enums\PetStatus;
use App\Enums\ReminderResponse;
use App\Enums\ReminderStatus;
use App\Enums\Role;
use App\Models\CareRecord;
use App\Models\Pet;
use App\Models\Reminder;
use App\Models\User;
use App\Models\VaccineProduct;
use App\Services\Reminders\ReminderPlanner;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;

/**
 * Milestone 4 demo data (fake only): vaccine and preventive care history, with
 * doses due today, tomorrow and in 7 days and doses missed 3 and 14 days ago, then
 * today's reminders planned and some marked as sent and answered so the board has
 * something to show. Nothing is texted.
 */
class DemoCareSeeder extends Seeder
{
    /** Days from today until the next dose, cycled over the pets. */
    private const DUE_IN = [0, 0, 1, 1, 7, 7, -3, -14, 30, 60, 120, 200];

    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        mt_srand(4);
        $vet = User::query()->where('role', Role::VET)->orderBy('email')->first();
        $products = VaccineProduct::query()->get();

        $pets = Pet::query()->where('status', PetStatus::ACTIVE)->orderBy('created_at')->orderBy('id')->limit(60)->get();

        foreach ($pets as $i => $pet) {
            $dueIn = self::DUE_IN[$i % count(self::DUE_IN)];
            $booster = $products->first(fn ($p) => $p->kind === CareKind::VACCINE && $p->species === $pet->species && $p->default_interval_days === 365)
                ?? $products->firstWhere('name', 'Anti-rabies');
            $rabies = $products->firstWhere('name', 'Anti-rabies');
            $deworm = $products->firstWhere('kind', CareKind::DEWORMING);

            // Last year's doses, superseded by this year's (no reminders for them).
            foreach ([$booster, $rabies] as $product) {
                $given = today()->addDays($dueIn)->subYears(2);
                $this->dose($pet, $product, $given, $given->copy()->addYear(), $vet);
            }

            // This year's doses: the next one is due $dueIn days from today.
            $this->dose($pet, $booster, today()->addDays($dueIn)->subYear(), today()->addDays($dueIn), $vet);
            $this->dose($pet, $rabies, today()->addDays($dueIn + 20)->subYear(), today()->addDays($dueIn + 20), $vet);
            $this->dose($pet, $deworm, today()->addDays($dueIn + 5)->subDays(90), today()->addDays($dueIn + 5), $vet);
        }

        app(ReminderPlanner::class)->plan();

        // Pretend some went out this morning and owners answered (fake statuses only).
        $responses = [ReminderResponse::NONE, ReminderResponse::CONFIRMED, ReminderResponse::NONE, ReminderResponse::RESCHEDULE_REQUESTED, ReminderResponse::DONE_ELSEWHERE];
        Reminder::query()->where('status', ReminderStatus::SCHEDULED)->orderBy('id')->get()
            ->each(function (Reminder $r, int $i) use ($responses): void {
                if ($i % 6 === 5) {
                    $r->forceFill(['status' => ReminderStatus::FAILED, 'attempts' => 3, 'flagged' => true, 'error' => 'Demo: number not reachable'])->save();

                    return;
                }
                $response = $responses[$i % count($responses)];
                $r->forceFill([
                    'status' => ReminderStatus::SENT,
                    'sent_at' => today()->setTime(7, 0),
                    'provider_message_id' => 'demo-'.($i + 1),
                    'provider_status' => 'sent',
                    'credits' => 1,
                    'attempts' => 1,
                    'response_status' => $response,
                    'responded_at' => $response === ReminderResponse::NONE ? null : today()->setTime(8, 10 + $i % 40),
                ])->save();
            });
    }

    private function dose(Pet $pet, ?VaccineProduct $product, CarbonInterface $given, CarbonInterface $next, ?User $vet): void
    {
        if ($product === null || $given->isFuture()) {
            return;
        }

        CareRecord::query()->create([
            'pet_id' => $pet->id,
            'vaccine_product_id' => $product->id,
            'kind' => $product->kind,
            'lot_number' => 'DEMO'.mt_rand(1000, 9999),
            'expiry_date' => $given->copy()->addYears(2)->toDateString(),
            'given_at' => $given->toDateString(),
            'given_by_id' => $vet?->id,
            'next_due_date' => $next->toDateString(),
        ]);
    }
}
