<?php

use Illuminate\Console\Scheduling\Schedule;

it('schedules all recurring work from SPEC 2.2', function () {
    $commands = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command)->implode("\n");

    foreach (['reminders:send', 'reminders:check-delivery', 'reminders:missed-doses', 'inventory:check-stock', 'backup:run', 'backup:clean', 'accesslog:verify'] as $command) {
        expect($commands)->toContain($command);
    }
});

it('previews today\'s reminders without sending', function () {
    seedClinic();

    $this->artisan('reminders:send --dry-run')
        ->expectsOutputToContain('Dry run: 0 reminder(s)')
        ->assertSuccessful();
});

it('does not fail before the clinic is set up', function () {
    $this->artisan('reminders:send')->expectsOutputToContain('No clinic is set up yet')->assertSuccessful();
});
