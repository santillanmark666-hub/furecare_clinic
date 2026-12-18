<?php

namespace App\Providers;

use App\Auth\Permissions;
use App\Http\Middleware\RequireAdminTwoFactor;
use App\Http\Middleware\RequirePasswordChange;
use App\Models\User;
use App\Services\Payments\NullPaymentGateway;
use App\Services\Payments\OnlinePaymentGateway;
use App\Services\Records\Attachments;
use App\Services\Sms\LogSmsProvider;
use App\Services\Sms\SemaphoreSmsProvider;
use App\Services\Sms\SmsProvider;
use App\Support\CurrentClinic;
use App\Support\SafeFilesystem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Windows-safe saving of compiled page templates (see SafeFilesystem). Bound before views are first used.
        $this->app->singleton('files', fn () => new SafeFilesystem);

        $this->app->scoped(CurrentClinic::class);

        $this->app->singleton(OnlinePaymentGateway::class, NullPaymentGateway::class);

        $this->app->scoped(SmsProvider::class, function ($app): SmsProvider {
            $provider = (string) config('vet.sms.provider', 'log');

            return match ($provider) {
                'log' => $app->make(LogSmsProvider::class),
                'semaphore' => SemaphoreSmsProvider::fromConfig(
                    $app->make(CurrentClinic::class)->settingsOrNull()?->sms_api_key,
                    $app->make(CurrentClinic::class)->settingsOrNull()?->sms_sender_name,
                ),
                default => throw new InvalidArgumentException("SMS provider [{$provider}] is not available yet."),
            };
        });
    }

    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureAuthorization();

        // Livewire's own upload limit is 12 MB; photos and files may be up to 25 MB (the forms say so).
        config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.Attachments::MAX_KB]]);

        // Re-run these on every Livewire action, not only on the first page load.
        Livewire::addPersistentMiddleware([
            RequireAdminTwoFactor::class,
            RequirePasswordChange::class,
        ]);
    }

    /**
     * Gates for every ability in the SPEC section 4 matrix. Model Policies are
     * discovered by name (App\Policies\{Model}Policy).
     */
    protected function configureAuthorization(): void
    {
        // Deactivated accounts can do nothing, whatever their role.
        Gate::before(fn (User $user): ?bool => $user->active ? null : false);

        foreach (Permissions::abilities() as $ability) {
            Gate::define($ability, fn (User $user): bool => Permissions::allows($user->role, $ability));
        }
    }

    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
