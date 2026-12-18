<?php

namespace App\Services\Reminders;

use App\Enums\AppointmentStatus;
use App\Enums\PetStatus;
use App\Enums\ReminderChannel;
use App\Enums\ReminderChannelPreference;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Models\Appointment;
use App\Models\CareRecord;
use App\Models\ClinicSettings;
use App\Models\Owner;
use App\Models\Reminder;
use App\Support\CurrentClinic;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;

/**
 * Decides who gets which reminder (SPEC 6.4). Runs daily at the send time:
 * - doses due in 7 days, 1 day and today (care offsets from settings);
 * - appointments tomorrow and today (appointment offsets);
 * - missed doses 3 and 14 days after the due date with no newer dose recorded.
 * Each (kind, record, offset) gets at most one reminder, so reruns are safe.
 */
final class ReminderPlanner
{
    public function __construct(private readonly CurrentClinic $clinic) {}

    /** @return int number of reminders created */
    public function plan(?CarbonInterface $today = null): int
    {
        $today = CarbonImmutable::instance($today ?? now())->startOfDay();
        $settings = $this->clinic->settings();
        $created = 0;

        foreach ($this->offsets($settings->care_reminder_offsets_days, [7, 1, 0]) as $offset) {
            foreach ($this->dueCare($today->addDays($offset)) as $care) {
                $created += $this->create(ReminderKind::CARE_DUE, $care->pet->owner, $care->pet_id, $care->id, $offset, $care->next_due_date, $today, $settings);
            }
        }

        foreach ($this->offsets($settings->missed_dose_follow_up_days, [3, 14]) as $days) {
            foreach ($this->dueCare($today->subDays($days)) as $care) {
                $created += $this->create(ReminderKind::CARE_MISSED, $care->pet->owner, $care->pet_id, $care->id, -$days, $care->next_due_date, $today, $settings);
            }
        }

        foreach ($this->offsets($settings->appointment_reminder_offsets_days, [1, 0]) as $offset) {
            $day = $today->addDays($offset);
            Appointment::query()
                ->with(['owner', 'pet'])
                ->whereIn('status', [AppointmentStatus::BOOKED, AppointmentStatus::CONFIRMED])
                ->whereBetween('starts_at', [$day->startOfDay(), $day->endOfDay()])
                ->get()
                ->each(function (Appointment $a) use (&$created, $offset, $today, $settings): void {
                    if ($a->pet && $a->pet->status !== PetStatus::ACTIVE) {
                        return;
                    }
                    $created += $this->create(ReminderKind::APPOINTMENT, $a->owner, $a->pet_id, $a->id, $offset, $a->starts_at, $today, $settings, $a->branch_id);
                });
        }

        return $created;
    }

    /**
     * Doses due on the day that still matter: not superseded by a newer dose of the
     * same product (or kind), pet active, follow-up wanted.
     *
     * @return Collection<int, CareRecord>
     */
    public function dueCare(CarbonInterface $dueDate): Collection
    {
        return CareRecord::query()
            ->with('pet.owner')
            ->whereDate('next_due_date', $dueDate->toDateString())
            ->where('no_follow_up', false)
            ->whereHas('pet', fn (Builder $q) => $q->where('status', PetStatus::ACTIVE))
            ->get()
            ->reject(fn (CareRecord $c) => self::isSuperseded($c))
            ->values();
    }

    public static function isSuperseded(CareRecord $care): bool
    {
        return CareRecord::query()
            ->where('pet_id', $care->pet_id)
            ->whereKeyNot($care->id)
            ->when($care->vaccine_product_id,
                fn (Builder $q) => $q->where('vaccine_product_id', $care->vaccine_product_id),
                fn (Builder $q) => $q->where('kind', $care->kind))
            ->where(fn (Builder $q) => $q->where('given_at', '>', $care->given_at)
                ->orWhere(fn (Builder $q) => $q->where('given_at', $care->given_at)->where('id', '>', $care->id)))
            ->exists();
    }

    public static function channelFor(Owner $owner): ReminderChannel
    {
        $smsOk = PhoneNumber::isValid($owner->mobile);
        $hasEmail = filled($owner->email);

        return match (true) {
            $owner->preferred_channel === ReminderChannelPreference::EMAIL && $hasEmail => ReminderChannel::EMAIL,
            ! $smsOk && $hasEmail => ReminderChannel::EMAIL,
            default => ReminderChannel::SMS,
        };
    }

    /** The send time today, moved to the end of quiet hours if it falls inside them. */
    public static function sendAt(CarbonImmutable $day, ClinicSettings $settings): CarbonImmutable
    {
        $at = $day->setTimeFromTimeString($settings->reminder_send_time ?: '07:00');

        return QuietHours::inside($at, $settings) ? QuietHours::nextAllowed($at, $settings) : $at;
    }

    private function create(ReminderKind $kind, ?Owner $owner, ?string $petId, string $relatedId, int $offset, ?CarbonInterface $due, CarbonImmutable $today, ClinicSettings $settings, ?string $branchId = null): int
    {
        if ($owner === null || ! $owner->canReceiveReminders()) {
            return 0;
        }

        try {
            $reminder = Reminder::query()->firstOrCreate(
                ['kind' => $kind, 'related_id' => $relatedId, 'offset_days' => $offset],
                [
                    'branch_id' => $branchId ?? $settings->branch_id,
                    'owner_id' => $owner->id,
                    'pet_id' => $petId,
                    'due_date' => $due?->toDateString(),
                    'channel' => self::channelFor($owner),
                    'scheduled_for' => self::sendAt($today, $settings),
                    'status' => ReminderStatus::SCHEDULED,
                ],
            );
        } catch (QueryException) {
            return 0; // created by a parallel run
        }

        return $reminder->wasRecentlyCreated ? 1 : 0;
    }

    /**
     * @param  mixed  $value  settings array
     * @param  list<int>  $default
     * @return list<int>
     */
    private function offsets(mixed $value, array $default): array
    {
        $list = is_array($value) && $value !== [] ? $value : $default;

        return array_values(array_unique(array_map('intval', $list)));
    }
}
