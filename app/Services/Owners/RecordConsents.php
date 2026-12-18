<?php

namespace App\Services\Owners;

use App\Enums\AccessAction;
use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Enums\ReminderStatus;
use App\Models\ConsentRecord;
use App\Models\Owner;
use App\Models\Reminder;
use App\Services\AccessLogger;
use Carbon\CarbonInterface;

/**
 * Records an owner's consents (SPEC 6.1). Each change is a new row, so the full
 * history of who recorded what, how and when is kept. Withdrawing reminder
 * consent cancels every scheduled reminder for the owner (SPEC 6.4).
 */
final class RecordConsents
{
    public function __construct(private readonly AccessLogger $accessLog) {}

    /**
     * @param  array<string, bool>  $given  keyed by ConsentType value
     * @return int number of consent rows written (unchanged consents are skipped)
     */
    public function __invoke(Owner $owner, array $given, ConsentMethod $method, CarbonInterface $date): int
    {
        $written = 0;

        foreach (ConsentType::cases() as $type) {
            if (! array_key_exists($type->value, $given)) {
                continue;
            }

            $value = (bool) $given[$type->value];
            $current = $owner->consentFor($type);
            if ($current !== null && $current->given === $value) {
                continue;
            }

            ConsentRecord::query()->create([
                'owner_id' => $owner->id,
                'type' => $type,
                'given' => $value,
                'recorded_at' => $date,
                'recorded_by_id' => auth()->id(),
                'method' => $method,
            ]);
            $written++;

            if ($type === ConsentType::REMINDERS && ! $value) {
                Reminder::query()
                    ->where('owner_id', $owner->id)
                    ->whereIn('status', [ReminderStatus::SCHEDULED, ReminderStatus::QUEUED])
                    ->update(['status' => ReminderStatus::CANCELLED, 'error' => 'Reminder consent withdrawn', 'updated_at' => now()]);
            }
        }

        if ($written > 0) {
            $owner->unsetRelation('consents');
            $this->accessLog->log(AccessAction::UPDATE, $owner, details: [
                'change' => 'consent',
                'given' => $given,
                'method' => $method->value,
            ]);
        }

        return $written;
    }
}
