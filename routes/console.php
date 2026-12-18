<?php

/*
| All recurring work (SPEC 2.2). Times are Asia/Manila.
|
| Development on Windows: run `php artisan schedule:work` and `php artisan queue:work`
| in two terminals, or add the Task Scheduler task described in the README.
| Production: one cron line running `php artisan schedule:run` every minute,
| plus a Supervisor-managed `queue:work` (see README).
*/

use App\Models\Branch;
use App\Models\ClinicSettings;
use App\Services\Inventory\StockAlerts;
use App\Services\Reminders\DeliveryChecker;
use App\Services\Reminders\ReminderPlanner;
use App\Services\Reminders\ReminderSender;
use App\Support\CurrentClinic;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Reminder jobs (SPEC 6.4) and the daily stock check (SPEC 6.6).
Artisan::command('reminders:check-delivery', function (DeliveryChecker $checker, ReminderSender $sender, CurrentClinic $clinic) {
    if ($clinic->settingsOrNull() === null) {
        return;
    }
    $result = $checker->check();
    $retried = $sender->sendDue(); // texts waiting for a retry (outside quiet hours)
    $this->info("Checked {$result['checked']} text(s); {$result['failed']} failed; resent {$retried['sent']}.");
})->purpose('Poll the SMS provider for delivery status of texts sent in the last 48 hours');

Artisan::command('reminders:missed-doses', function (ReminderPlanner $planner, ReminderSender $sender, CurrentClinic $clinic) {
    if ($clinic->settingsOrNull() === null) {
        return;
    }
    $created = $planner->plan();
    $totals = $sender->sendDue();
    $this->info("Planned {$created}; sent {$totals['sent']}.");
})->purpose('Send follow-ups for doses not recorded 3 and 14 days after they were due');

Artisan::command('inventory:check-stock', function (StockAlerts $alerts, CurrentClinic $clinic) {
    foreach (Branch::query()->where('active', true)->orderBy('created_at')->get() as $branch) {
        $clinic->useBranch($branch);
        $s = $alerts->snapshot();
        $this->info("{$branch->name} – Below reorder level: {$s['low']}; expiring within 60 days: {$s['expiring']}; expired with stock left: {$s['expired']}.");
    }
    $clinic->forget();
})->purpose('Flag items below reorder level and batches expiring within 60 days');

/** Reminder send time from settings; 07:00 if the database is not ready yet. */
$sendTime = (function (): string {
    try {
        $time = ClinicSettings::query()->orderBy('created_at')->value('reminder_send_time');

        return is_string($time) && preg_match('/^\d{2}:\d{2}$/', $time) ? $time : '07:00';
    } catch (Throwable) {
        return '07:00';
    }
})();

$tz = (string) config('app.timezone', 'Asia/Manila');

Schedule::command('reminders:send')
    ->dailyAt($sendTime)->timezone($tz)
    ->withoutOverlapping()->onOneServer();

Schedule::command('reminders:check-delivery')
    ->everyFifteenMinutes()
    ->withoutOverlapping()->onOneServer();

Schedule::command('reminders:missed-doses')
    ->dailyAt('07:30')->timezone($tz)
    ->withoutOverlapping()->onOneServer();

Schedule::command('inventory:check-stock')
    ->dailyAt('06:00')->timezone($tz)
    ->withoutOverlapping()->onOneServer();

Schedule::command('accesslog:verify')
    ->dailyAt('02:30')->timezone($tz)
    ->onOneServer();

// Nightly encrypted backup of the database and uploaded files (spatie/laravel-backup).
Schedule::command('backup:clean')->dailyAt('01:00')->timezone($tz)->onOneServer();
Schedule::command('backup:run')->dailyAt('01:30')->timezone($tz)->withoutOverlapping()->onOneServer();
// Monthly proof that the newest backup can be opened (the full load test is run by hand, see HANDOVER.md).
Schedule::command('backup:restore-test')->monthlyOn(1, '03:00')->timezone($tz)->onOneServer();
Schedule::command('backup:monitor')->dailyAt('08:00')->timezone($tz)->onOneServer();

// Shared hosting without Supervisor: work the queue from the scheduler (SPEC 2.2).
Schedule::command('queue:work --stop-when-empty --max-time=55 --tries=3')
    ->everyMinute()
    ->withoutOverlapping()
    ->when(fn (): bool => (bool) config('vet.queue.run_from_scheduler'));
