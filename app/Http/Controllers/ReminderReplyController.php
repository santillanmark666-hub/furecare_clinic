<?php

namespace App\Http\Controllers;

use App\Enums\AccessAction;
use App\Enums\AppointmentStatus;
use App\Enums\BookingRequestStatus;
use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Enums\ReminderKind;
use App\Enums\ReminderResponse;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\BookingRequest;
use App\Models\BranchHour;
use App\Models\Reminder;
use App\Models\User;
use App\Services\AccessLogger;
use App\Services\Owners\RecordConsents;
use App\Services\Reminders\ReminderSender;
use App\Support\CurrentClinic;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Public reply page for reminder links (SPEC 6.4). No login. The token is random,
 * single use and expires 14 days after the due date; only its hash is stored. The
 * page shows only the pet's name, the item, the date and the clinic's details.
 */
class ReminderReplyController extends Controller
{
    public function show(string $token, CurrentClinic $clinic, ReminderSender $sender): View
    {
        $reminder = $this->find($token);

        return view('reminder-reply', [
            'reminder' => $reminder,
            'settings' => $clinic->settingsOrNull(),
            'branch' => $clinic->branch(),
            'details' => $reminder ? $sender->describe($reminder) : null,
            'slots' => $reminder ? $this->openSlots($clinic) : [],
            'answered' => session('answered'),
        ]);
    }

    public function respond(Request $request, string $token, AccessLogger $accessLog, RecordConsents $consents, CurrentClinic $clinic): RedirectResponse
    {
        $reminder = $this->find($token);
        if ($reminder === null) {
            return redirect()->route('reminders.reply', $token);
        }

        $data = $request->validate([
            'answer' => ['required', Rule::in(['CONFIRMED', 'RESCHEDULE_REQUESTED', 'DONE_ELSEWHERE', 'OPTED_OUT'])],
            'slot' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$|^callback$/'],
        ]);
        $answer = ReminderResponse::from($data['answer']);

        if ($answer === ReminderResponse::RESCHEDULE_REQUESTED) {
            $slot = ($data['slot'] ?? 'callback') === 'callback' ? null : CarbonImmutable::parse($data['slot']);
            $owner = $reminder->owner;
            BookingRequest::query()->create([
                'branch_id' => $clinic->branch()->id,
                'owner_name' => $owner->full_name,
                'mobile' => (string) $owner->mobile,
                'email' => $owner->email,
                'pet_name' => $reminder->pet->name ?? '',
                'species' => $reminder->pet?->species,
                'preferred_date' => $slot?->toDateString(),
                'preferred_time' => $slot?->format('H:i') ?? 'CALLBACK',
                'reason' => __('reminders.kinds.'.$reminder->kind->value),
                'reminder_id' => $reminder->id,
                'consent_data' => true,
                'consent_reminders' => true,
                'status' => BookingRequestStatus::NEW,
            ]);
        }

        if ($answer === ReminderResponse::OPTED_OUT) {
            $consents($reminder->owner, [ConsentType::REMINDERS->value => false], ConsentMethod::ONLINE, now());
        }

        if ($answer === ReminderResponse::CONFIRMED && $reminder->kind === ReminderKind::APPOINTMENT) {
            Appointment::query()->whereKey($reminder->related_id)->where('status', AppointmentStatus::BOOKED)
                ->update(['status' => AppointmentStatus::CONFIRMED]);
        }

        // Single use: the hash is cleared, so the link cannot be used again.
        $reminder->forceFill([
            'response_status' => $answer,
            'responded_at' => now(),
            'response_token_hash' => null,
            'last_action' => 'reply:'.$answer->value,
            'last_action_at' => now(),
        ])->save();

        $accessLog->log(AccessAction::UPDATE, $reminder, ownerId: $reminder->owner_id, details: ['response' => $answer->value, 'source' => 'reply_page']);

        return redirect()->route('reminders.reply', $token)->with('answered', $answer->value);
    }

    private function find(string $token): ?Reminder
    {
        if (strlen($token) < 20 || strlen($token) > 64) {
            return null;
        }

        $reminder = Reminder::query()->with(['owner', 'pet'])->where('response_token_hash', hash('sha256', $token))->first();

        if ($reminder === null || ($reminder->token_expires_at && $reminder->token_expires_at->isPast())) {
            return null;
        }

        return $reminder;
    }

    /**
     * Up to 8 open hourly times in the next 7 days when at least one vet is free.
     *
     * @return list<CarbonImmutable>
     */
    private function openSlots(CurrentClinic $clinic): array
    {
        $branchId = $clinic->branch()->id;
        $vets = User::query()->where('role', Role::VET)->where('active', true)->count();
        if ($vets === 0) {
            return [];
        }

        $hours = BranchHour::query()->where('branch_id', $branchId)->get()->keyBy('day_of_week');
        $slots = [];

        for ($d = 1; $d <= 7 && count($slots) < 8; $d++) {
            $day = CarbonImmutable::today()->addDays($d);
            $h = $hours->get($day->dayOfWeekIso);
            if ($h && ($h->closed || ! $h->opens_at)) {
                continue;
            }
            $open = (int) substr((string) ($h->opens_at ?? '08:00'), 0, 2) + 1;
            $close = (int) substr((string) ($h->closes_at ?? '17:00'), 0, 2) - 1;

            $taken = Appointment::query()
                ->where('branch_id', $branchId)
                ->whereBetween('starts_at', [$day->startOfDay(), $day->endOfDay()])
                ->whereNotIn('status', [AppointmentStatus::CANCELLED, AppointmentStatus::NO_SHOW])
                ->get(['starts_at', 'duration_minutes']);

            for ($hour = $open; $hour <= $close && count($slots) < 8; $hour += 2) {
                $start = $day->setTime($hour, 0);
                $busy = $taken->filter(fn ($a) => $a->starts_at->lt($start->addMinutes(30)) && $a->starts_at->addMinutes($a->duration_minutes)->gt($start))->count();
                if ($busy < $vets) {
                    $slots[] = $start;
                }
            }
        }

        return $slots;
    }
}
