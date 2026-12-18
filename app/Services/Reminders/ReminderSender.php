<?php

namespace App\Services\Reminders;

use App\Enums\AppointmentStatus;
use App\Enums\PetStatus;
use App\Enums\ReminderChannel;
use App\Enums\ReminderChannelPreference;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Mail\ReminderMail;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\CareRecord;
use App\Models\Reminder;
use App\Services\Sms\SmsMessage;
use App\Services\Sms\SmsProvider;
use App\Services\Sms\SmsSendResult;
use App\Support\CurrentClinic;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends reminders (SPEC 6.4): SMS first, email when the owner chose email or both,
 * has no valid mobile, or the SMS still fails after 3 tries. Checks consent and
 * relevance again right before sending, respects quiet hours and the SMS budget,
 * and never logs message contents.
 */
final class ReminderSender
{
    public const MAX_SMS_ATTEMPTS = 3;

    public const REPLY_DAYS_AFTER_DUE = 14;

    public function __construct(
        private readonly SmsProvider $sms,
        private readonly CurrentClinic $clinic,
        private readonly SmsBudget $budget,
    ) {}

    /** @return array{sent: int, failed: int, cancelled: int, held: int} */
    public function sendDue(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $totals = ['sent' => 0, 'failed' => 0, 'cancelled' => 0, 'held' => 0];

        // Each branch sends with its own settings (quiet hours, sender name, SMS budget).
        foreach (Branch::query()->where('active', true)->orderBy('created_at')->get() as $branch) {
            $this->clinic->useBranch($branch);
            $this->sendDueFor($now, $totals);
        }
        $this->clinic->forget();

        return $totals;
    }

    /** @param array{sent: int, failed: int, cancelled: int, held: int} $totals */
    private function sendDueFor(CarbonImmutable $now, array &$totals): void
    {
        if (QuietHours::inside($now, $this->clinic->settings())) {
            return;
        }

        Reminder::query()
            ->where(fn ($q) => SmsBudget::forBranch($q, $this->clinic->branch()->id))
            ->with(['owner', 'pet'])
            ->whereIn('status', [ReminderStatus::SCHEDULED, ReminderStatus::QUEUED])
            ->whereIn('kind', [ReminderKind::CARE_DUE, ReminderKind::CARE_MISSED, ReminderKind::APPOINTMENT])
            ->where('scheduled_for', '<=', $now)
            ->orderBy('scheduled_for')
            ->limit(500)
            ->get()
            ->each(function (Reminder $reminder) use (&$totals): void {
                $result = $this->send($reminder);
                $totals[$result]++;
            });
    }

    /** @return 'sent'|'failed'|'cancelled'|'held' */
    public function send(Reminder $reminder): string
    {
        if (! $this->stillWanted($reminder)) {
            $reminder->forceFill(['status' => ReminderStatus::CANCELLED])->save();

            return 'cancelled';
        }

        $link = $this->newReplyLink($reminder);
        $owner = $reminder->owner;
        $wantsEmailToo = $owner->preferred_channel === ReminderChannelPreference::BOTH && filled($owner->email);

        if ($reminder->channel === ReminderChannel::EMAIL) {
            return $this->sendEmail($reminder, $link) ? 'sent' : 'failed';
        }

        $body = $this->body($reminder, $link);
        $message = new SmsMessage((string) $owner->mobile, $body, $this->clinic->settings()->sms_sender_name);

        if (! $this->budget->allows($message->credits())) {
            $reminder->forceFill(['status' => ReminderStatus::QUEUED, 'flagged' => true, 'error' => 'Monthly SMS budget reached'])->save();

            return 'held';
        }

        try {
            $result = $this->sms->send($message);
        } catch (Throwable $e) {
            $result = new SmsSendResult(false, error: class_basename($e));
        }

        $attempts = $reminder->attempts + 1;

        if ($result->accepted) {
            $reminder->forceFill([
                'status' => ReminderStatus::SENT,
                'sent_at' => now(),
                'provider_message_id' => $result->providerMessageId,
                'provider_status' => $result->providerStatus,
                'credits' => $result->credits,
                'attempts' => $attempts,
                'error' => null,
            ])->save();

            if ($wantsEmailToo) {
                $this->sendEmail($reminder, $link, keepStatus: true);
            }

            return 'sent';
        }

        $reminder->forceFill([
            'attempts' => $attempts,
            'error' => $result->error,
            'status' => $attempts >= self::MAX_SMS_ATTEMPTS ? ReminderStatus::FAILED : ReminderStatus::QUEUED,
            'flagged' => $attempts >= self::MAX_SMS_ATTEMPTS,
        ])->save();

        if ($attempts >= self::MAX_SMS_ATTEMPTS && filled($owner->email)) {
            $this->sendEmail($reminder, $link, keepStatus: true);
        }

        return 'failed';
    }

    /** Called by the delivery check when the provider reports a failed text. */
    public function retryFailed(Reminder $reminder): void
    {
        if ($reminder->attempts >= self::MAX_SMS_ATTEMPTS) {
            $reminder->forceFill(['status' => ReminderStatus::FAILED, 'flagged' => true])->save();
            if (filled($reminder->owner->email) && $reminder->email_sent_at === null) {
                $this->sendEmail($reminder, $this->newReplyLink($reminder), keepStatus: true);
            }

            return;
        }

        $reminder->forceFill(['status' => ReminderStatus::QUEUED])->save();
        $this->send($reminder);
    }

    public function stillWanted(Reminder $reminder): bool
    {
        $owner = $reminder->owner;
        if ($owner === null || ! $owner->canReceiveReminders()) {
            return false;
        }
        if ($reminder->pet && $reminder->pet->status !== PetStatus::ACTIVE) {
            return false;
        }
        if ($reminder->channel === ReminderChannel::SMS && ! PhoneNumber::isValid($owner->mobile) && blank($owner->email)) {
            return false;
        }

        return match ($reminder->kind) {
            ReminderKind::CARE_DUE, ReminderKind::CARE_MISSED => ($care = CareRecord::query()->find($reminder->related_id)) !== null
                && ! $care->no_follow_up
                && ! ReminderPlanner::isSuperseded($care),
            ReminderKind::APPOINTMENT => ($a = Appointment::query()->find($reminder->related_id)) !== null
                && in_array($a->status, [AppointmentStatus::BOOKED, AppointmentStatus::CONFIRMED], true)
                && $a->starts_at->isFuture(),
            default => false,
        };
    }

    public function body(Reminder $reminder, string $link): string
    {
        $settings = $this->clinic->settings();

        return ReminderTemplates::render(ReminderTemplates::for($reminder->kind, $settings), $this->values($reminder, $link));
    }

    /** @return array<string, string> */
    public function values(Reminder $reminder, string $link): array
    {
        $settings = $this->clinic->settings();
        [$item, $date, $time] = $this->describe($reminder);

        return [
            '{clinic}' => (string) ($settings->sms_sender_name ?: Str::limit($settings->clinic_name, 20, '')),
            '{owner}' => $reminder->owner->firstName(),
            '{pet}' => $reminder->pet->name ?? '',
            '{item}' => $item,
            '{date}' => $date,
            '{time}' => $time,
            '{link}' => $link,
            '{phone}' => PhoneNumber::display($settings->contact_phone ?? $this->clinic->branch()->phone),
        ];
    }

    /** @return array{0: string, 1: string, 2: string} item, date, time */
    public function describe(Reminder $reminder): array
    {
        if ($reminder->kind === ReminderKind::APPOINTMENT) {
            $a = Appointment::query()->with('serviceType')->find($reminder->related_id);

            return [$a?->serviceType->name ?? __('reminders.appointment'), $a?->starts_at->format('D j M') ?? '', $a?->starts_at->format('g:i A') ?? ''];
        }

        $care = CareRecord::query()->with('vaccineProduct')->find($reminder->related_id);

        return [
            $care?->vaccineProduct->name ?? ($care ? __('records.care_kind.'.$care->kind->value) : ''),
            $reminder->due_date?->format('D j M') ?? $care?->next_due_date?->format('D j M') ?? '',
            '',
        ];
    }

    /** A new single-use reply token; only its hash is stored (SPEC 6.4). */
    private function newReplyLink(Reminder $reminder): string
    {
        $token = Str::random(24);
        $due = $reminder->due_date ?? CarbonImmutable::today();

        $reminder->forceFill([
            'response_token_hash' => hash('sha256', $token),
            'token_expires_at' => CarbonImmutable::parse($due)->addDays(self::REPLY_DAYS_AFTER_DUE)->endOfDay(),
        ])->save();

        return route('reminders.reply', $token);
    }

    private function sendEmail(Reminder $reminder, string $link, bool $keepStatus = false): bool
    {
        $email = $reminder->owner->email;
        if (blank($email)) {
            if (! $keepStatus) {
                $reminder->forceFill(['status' => ReminderStatus::FAILED, 'error' => 'No email address', 'flagged' => true])->save();
            }

            return false;
        }

        try {
            Mail::to($email)->send(new ReminderMail($this->body($reminder, $link), $this->clinic->settings()->clinic_name));
        } catch (Throwable $e) {
            if (! $keepStatus) {
                $reminder->forceFill(['status' => ReminderStatus::FAILED, 'error' => class_basename($e), 'flagged' => true])->save();
            }

            return false;
        }

        $reminder->forceFill(array_filter([
            'email_sent_at' => now(),
            'status' => $keepStatus ? null : ReminderStatus::SENT,
            'sent_at' => $keepStatus ? null : now(),
        ]))->save();

        return true;
    }
}
