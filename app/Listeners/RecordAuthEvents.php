<?php

namespace App\Listeners;

use App\Enums\AccessAction;
use App\Models\User;
use App\Services\AccessLogger;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;

/**
 * Writes LOGIN and LOGOUT rows to the access log and stamps last_login_at.
 * Registered by Laravel's event discovery (handle* methods, by type-hinted event).
 */
class RecordAuthEvents
{
    public function __construct(private readonly AccessLogger $accessLog) {}

    public function handleLogin(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
        session()->put('last_activity_at', now()->getTimestamp());

        $this->accessLog->log(AccessAction::LOGIN, $event->user, user: $event->user);
    }

    public function handleLogout(Logout $event): void
    {
        if ($event->user instanceof User) {
            $this->accessLog->log(AccessAction::LOGOUT, $event->user, user: $event->user);
        }
    }
}
