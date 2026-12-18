<?php

namespace App\Services\Appointments;

use App\Enums\ReminderChannel;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Models\Appointment;
use App\Models\BookingRequest;
use App\Models\Reminder;
use App\Services\Sms\SmsMessage;
use App\Services\Sms\SmsProvider;
use App\Support\CurrentClinic;
use Throwable;

/**
 * Tells the owner by SMS that their online booking request was confirmed or
 * declined (SPEC 6.5). This is a reply to the owner's own request, so it does
 * not need reminder consent; it is never used for anything else. A confirmation
 * is recorded as a BOOKING_CONFIRMATION reminder row so it appears in the
 * reminder history and SMS budget (Milestone 4).
 */
final class BookingNotifier
{
    public function __construct(
        private readonly SmsProvider $sms,
        private readonly CurrentClinic $clinic,
    ) {}

    public function confirmed(BookingRequest $request, Appointment $appointment): void
    {
        $body = __('appointments.sms.confirmed', [
            'clinic' => $this->clinic->settings()->clinic_name,
            'pet' => $appointment->pet->name ?? $request->pet_name,
            'date' => $appointment->starts_at->format('D j M'),
            'time' => $appointment->starts_at->format('g:i A'),
            'phone' => $this->phone(),
        ]);

        $reminder = Reminder::query()->create([
            'owner_id' => $appointment->owner_id,
            'pet_id' => $appointment->pet_id,
            'kind' => ReminderKind::BOOKING_CONFIRMATION,
            'related_id' => $request->id,
            'channel' => ReminderChannel::SMS,
            'scheduled_for' => now(),
            'status' => ReminderStatus::QUEUED,
        ]);

        $this->send($request->mobile, $body, $reminder);
    }

    public function declined(BookingRequest $request): void
    {
        $this->send($request->mobile, __('appointments.sms.declined', [
            'clinic' => $this->clinic->settings()->clinic_name,
            'pet' => $request->pet_name,
            'phone' => $this->phone(),
        ]));
    }

    private function phone(): string
    {
        return (string) ($this->clinic->settings()->contact_phone ?? $this->clinic->branch()->phone);
    }

    private function send(string $mobile, string $body, ?Reminder $reminder = null): void
    {
        try {
            $result = $this->sms->send(new SmsMessage($mobile, $body, $this->clinic->settings()->sms_sender_name));
        } catch (Throwable $e) {
            $reminder?->forceFill(['status' => ReminderStatus::FAILED, 'error' => class_basename($e), 'attempts' => 1])->save();

            return;
        }

        $reminder?->forceFill([
            'status' => $result->accepted ? ReminderStatus::SENT : ReminderStatus::FAILED,
            'sent_at' => $result->accepted ? now() : null,
            'provider_message_id' => $result->providerMessageId,
            'provider_status' => $result->providerStatus,
            'credits' => $result->credits,
            'error' => $result->error,
            'attempts' => 1,
        ])->save();
    }
}
