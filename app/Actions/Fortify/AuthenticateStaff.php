<?php

namespace App\Actions\Fortify;

use App\Enums\AccessAction;
use App\Models\User;
use App\Services\AccessLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Fortify login callback (also used before the two-factor challenge).
 *
 * - 5 wrong passwords lock the account for 15 minutes (SPEC 6.8).
 * - Deactivated accounts cannot sign in.
 * - Every failure writes LOGIN_FAILED to the access log; LOGIN is written by
 *   the Login event listener once sign-in (including any two-step code) completes.
 */
class AuthenticateStaff
{
    public function __construct(private readonly AccessLogger $accessLog) {}

    public function __invoke(Request $request): ?User
    {
        $email = Str::lower(trim((string) $request->input('email')));
        $password = (string) $request->input('password');

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            // Same work as a real check so response time does not reveal which emails exist.
            Hash::check($password, '$2y$12$'.str_repeat('a', 53));
            $this->accessLog->log(AccessAction::LOGIN_FAILED, 'User', details: ['reason' => 'unknown_email']);

            return null;
        }

        if ($user->isLocked()) {
            $this->accessLog->log(AccessAction::LOGIN_FAILED, $user, details: ['reason' => 'locked'], user: $user);

            throw ValidationException::withMessages([
                'email' => __('vet.auth.locked', ['minutes' => (int) ceil(now()->diffInMinutes($user->locked_until, true)) ?: 1]),
            ]);
        }

        if (! Hash::check($password, $user->password)) {
            $this->recordFailure($user);

            return null;
        }

        if (! $user->active) {
            $this->accessLog->log(AccessAction::LOGIN_FAILED, $user, details: ['reason' => 'inactive'], user: $user);

            throw ValidationException::withMessages(['email' => __('vet.auth.inactive')]);
        }

        if ($user->failed_login_count > 0 || $user->locked_until !== null) {
            $user->forceFill(['failed_login_count' => 0, 'locked_until' => null])->saveQuietly();
        }

        return $user;
    }

    private function recordFailure(User $user): void
    {
        $max = (int) config('vet.auth.max_failed_logins', 5);
        $count = $user->failed_login_count + 1;
        $locked = $count >= $max;

        $user->forceFill([
            'failed_login_count' => $locked ? 0 : $count,
            'locked_until' => $locked ? now()->addMinutes((int) config('vet.auth.lockout_minutes', 15)) : null,
        ])->saveQuietly();

        $this->accessLog->log(
            AccessAction::LOGIN_FAILED,
            $user,
            details: ['reason' => 'wrong_password', 'locked' => $locked],
            user: $user,
        );

        if ($locked) {
            throw ValidationException::withMessages([
                'email' => __('vet.auth.locked', ['minutes' => (int) config('vet.auth.lockout_minutes', 15)]),
            ]);
        }
    }
}
