<?php

namespace App\Services\Privacy;

use App\Enums\AccessAction;
use App\Enums\ReminderStatus;
use App\Models\Owner;
use App\Models\Reminder;
use App\Services\AccessLogger;
use Illuminate\Support\Facades\DB;

/**
 * Replaces an owner's identifying details with placeholders (SPEC 7.2). Pets, visits and invoices
 * stay linked to the same owner id, so clinical and financial records remain. Cannot be undone.
 */
final class OwnerAnonymiser
{
    public function __construct(private readonly AccessLogger $accessLog) {}

    public function __invoke(Owner $owner): void
    {
        DB::transaction(function () use ($owner): void {
            $owner->forceFill([
                'full_name' => 'Anonymised owner '.strtoupper(substr((string) $owner->id, -6)),
                'mobile' => null,
                'email' => null,
                'address' => null,
                'secondary_contact_name' => null,
                'secondary_contact_mobile' => null,
                'notes' => null,
                'anonymised_at' => now(),
            ])->save();

            Reminder::query()->where('owner_id', $owner->id)->whereIn('status', [ReminderStatus::SCHEDULED, ReminderStatus::QUEUED])
                ->update(['status' => ReminderStatus::CANCELLED, 'error' => 'Owner anonymised', 'updated_at' => now()]);

            $this->accessLog->log(AccessAction::UPDATE, $owner, ownerId: $owner->id, details: ['change' => 'anonymised']);
        });
    }
}
