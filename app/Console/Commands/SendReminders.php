<?php

namespace App\Console\Commands;

use App\Enums\ReminderStatus;
use App\Models\Reminder;
use App\Services\Reminders\ReminderPlanner;
use App\Services\Reminders\ReminderSender;
use App\Support\CurrentClinic;
use Illuminate\Console\Command;

/**
 * Daily reminder run at the send time (SPEC 6.4): plans today's reminders (doses due
 * in 7 days, 1 day and today; appointments tomorrow and today; missed doses) and
 * sends those due now. --dry-run plans and lists them without sending.
 */
class SendReminders extends Command
{
    protected $signature = 'reminders:send {--dry-run : Plan and list today\'s reminders without sending}';

    protected $description = 'Plan and send today\'s vaccine, missed-dose and appointment reminders';

    public function handle(ReminderPlanner $planner, ReminderSender $sender, CurrentClinic $clinic): int
    {
        if ($clinic->settingsOrNull() === null) {
            $this->warn('No clinic is set up yet (run php artisan db:seed). Nothing to send.');

            return self::SUCCESS;
        }

        $created = $planner->plan();
        $this->info("Planned {$created} new reminder(s).");

        if ($this->option('dry-run')) {
            $due = Reminder::query()
                ->with(['owner:id,full_name', 'pet:id,name'])
                ->whereIn('status', [ReminderStatus::SCHEDULED, ReminderStatus::QUEUED])
                ->whereBetween('scheduled_for', [now()->startOfDay(), now()->endOfDay()])
                ->orderBy('scheduled_for')
                ->get();
            $this->info("Dry run: {$due->count()} reminder(s) for today. Nothing was sent.");
            $this->table(['Time', 'Owner', 'Pet', 'Kind', 'Channel'], $due->map(fn (Reminder $r) => [
                $r->scheduled_for->format('H:i'), $r->owner?->full_name, $r->pet?->name, $r->kind->value, $r->channel->value,
            ])->all());

            return self::SUCCESS;
        }

        $totals = $sender->sendDue();
        $this->info("Sent {$totals['sent']}, failed {$totals['failed']}, cancelled {$totals['cancelled']}, held by budget {$totals['held']}.");

        return self::SUCCESS;
    }
}
