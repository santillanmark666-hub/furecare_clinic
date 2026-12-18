<?php

namespace App\Services\Reminders;

use App\Enums\ReminderChannel;
use App\Enums\ReminderStatus;
use App\Models\Reminder;
use App\Services\Sms\DeliveryStatus;
use App\Services\Sms\SmsProvider;

/**
 * Every 15 minutes: asks the provider about texts sent in the last 48 hours that are
 * not final yet (SPEC 6.4). Failed or refunded texts are retried, then fall back to
 * email and are flagged on the board. At most 200 lookups per run.
 */
final class DeliveryChecker
{
    public const LIMIT = 200;

    public function __construct(
        private readonly SmsProvider $sms,
        private readonly ReminderSender $sender,
    ) {}

    /** @return array{checked: int, failed: int} */
    public function check(): array
    {
        $checked = 0;
        $failed = 0;

        Reminder::query()
            ->with(['owner', 'pet'])
            ->where('channel', ReminderChannel::SMS)
            ->where('status', ReminderStatus::SENT)
            ->whereNotNull('provider_message_id')
            ->where('sent_at', '>=', now()->subHours(48))
            ->where(fn ($q) => $q->whereNull('provider_status')->orWhereNotIn('provider_status', ['sent', 'Sent', 'SENT']))
            ->orderBy('sent_at')
            ->limit(self::LIMIT)
            ->get()
            ->each(function (Reminder $reminder) use (&$checked, &$failed): void {
                $status = $this->sms->status((string) $reminder->provider_message_id);
                $checked++;
                if ($status === DeliveryStatus::UNKNOWN) {
                    return;
                }

                $reminder->forceFill(['provider_status' => strtolower($status->value)])->save();

                if (in_array($status, [DeliveryStatus::FAILED, DeliveryStatus::REFUNDED], true)) {
                    $failed++;
                    if ($status === DeliveryStatus::REFUNDED) {
                        $reminder->forceFill(['credits' => 0])->save();
                    }
                    $this->sender->retryFailed($reminder);
                }
            });

        return ['checked' => $checked, 'failed' => $failed];
    }
}
