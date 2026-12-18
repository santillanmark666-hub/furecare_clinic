<?php

namespace Database\Factories;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'role' => Role::FRONT_DESK,
            'active' => true,
            'must_change_password' => false,
        ];
    }

    /** An admin with two-step login already set up (required for admins). */
    public function admin(): static
    {
        return $this->state(fn () => ['role' => Role::ADMIN])->withTwoFactor();
    }

    public function vet(): static
    {
        return $this->state(fn () => ['role' => Role::VET]);
    }

    public function frontDesk(): static
    {
        return $this->state(fn () => ['role' => Role::FRONT_DESK]);
    }

    public function owner(): static
    {
        return $this->state(fn () => ['role' => Role::OWNER]);
    }

    public function role(Role $role): static
    {
        return $role === Role::ADMIN ? $this->admin() : $this->state(fn () => ['role' => $role]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['active' => false]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the model has two-factor authentication configured.
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}
