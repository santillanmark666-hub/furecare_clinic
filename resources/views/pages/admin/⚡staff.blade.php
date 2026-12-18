<?php

use App\Enums\AccessAction;
use App\Enums\Role;
use App\Models\User;
use App\Services\AccessLogger;
use App\Support\CurrentClinic;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Staff accounts (SPEC 6.8): ADMIN creates, deactivates, unlocks and resets.
 * Temporary passwords are shown once to the admin and must be changed at first sign-in.
 */
new #[Title('Staff accounts')] class extends Component {
    public string $name = '';

    public string $email = '';

    public string $role = 'FRONT_DESK';

    /** Shown once after creating or resetting an account, then cleared. */
    public ?string $notice = null;

    public function mount(): void
    {
        $this->authorize('viewAny', User::class);
    }

    /** @return Collection<int, User> */
    #[Computed]
    public function users(): Collection
    {
        return User::query()->where('role', '!=', \App\Enums\Role::OWNER)->orderByDesc('active')->orderBy('name')->get();
    }

    /** @return array<string, string> */
    #[Computed]
    public function roles(): array
    {
        return collect([Role::ADMIN, Role::VET, Role::FRONT_DESK])
            ->mapWithKeys(fn (Role $r) => [$r->value => __('vet.roles.'.$r->value)])
            ->all();
    }

    public function create(AccessLogger $accessLog, CurrentClinic $clinic): void
    {
        $this->authorize('create', User::class);

        $this->email = Str::lower(trim($this->email));
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', Rule::in([Role::ADMIN->value, Role::VET->value, Role::FRONT_DESK->value])],
        ]);

        $password = Str::password(14, symbols: false);

        $user = new User([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => Role::from($validated['role']),
            'password' => $password,
            'branch_ids' => [$clinic->branch()->id],
            'active' => true,
            'must_change_password' => true,
        ]);
        // The admin vouches for the address; staff need not verify it by email.
        $user->email_verified_at = now();
        $user->save();

        $accessLog->log(AccessAction::CREATE, $user, details: ['role' => $user->role->value]);

        $this->notice = __('vet.staff.created', ['name' => $user->name, 'password' => $password]);
        $this->reset('name', 'email', 'role');
        unset($this->users);
        Flux::modal('add-staff')->close();
    }

    public function resetPassword(string $id, AccessLogger $accessLog): void
    {
        $user = User::query()->findOrFail($id);
        $this->authorize('resetPassword', $user);

        $password = Str::password(14, symbols: false);
        $user->forceFill([
            'password' => $password,
            'must_change_password' => true,
            'failed_login_count' => 0,
            'locked_until' => null,
        ])->save();

        $accessLog->log(AccessAction::UPDATE, $user, details: ['change' => 'password_reset']);

        $this->notice = __('vet.staff.password_reset', ['name' => $user->name, 'password' => $password]);
    }

    public function toggleActive(string $id, AccessLogger $accessLog): void
    {
        $user = User::query()->findOrFail($id);

        if ($user->active) {
            if (auth()->id() === $user->id) {
                Flux::toast(variant: 'danger', text: __('vet.staff.cannot_deactivate_self'));

                return;
            }
            $this->authorize('deactivate', $user);
        } else {
            $this->authorize('update', $user);
        }

        $user->forceFill(['active' => ! $user->active])->save();

        if (! $user->active) {
            // End their open sessions straight away.
            \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        $accessLog->log(AccessAction::UPDATE, $user, details: ['change' => $user->active ? 'reactivated' : 'deactivated']);

        unset($this->users);
        Flux::toast(text: __($user->active ? 'vet.staff.reactivated' : 'vet.staff.deactivated', ['name' => $user->name]));
    }

    public function unlock(string $id, AccessLogger $accessLog): void
    {
        $user = User::query()->findOrFail($id);
        $this->authorize('update', $user);

        $user->forceFill(['failed_login_count' => 0, 'locked_until' => null])->save();
        $accessLog->log(AccessAction::UPDATE, $user, details: ['change' => 'unlocked']);

        unset($this->users);
        Flux::toast(text: __('vet.staff.unlocked', ['name' => $user->name]));
    }

    public function dismissNotice(): void
    {
        $this->notice = null;
    }
}; ?>

<section class="w-full">
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('vet.staff.title') }}</flux:heading>
            <flux:text class="mt-1">{{ __('vet.staff.subtitle') }}</flux:text>
        </div>

        <flux:modal.trigger name="add-staff">
            <flux:button variant="primary" icon="plus" data-test="add-staff">{{ __('vet.staff.add') }}</flux:button>
        </flux:modal.trigger>
    </div>

    @if ($notice)
        <flux:callout variant="warning" icon="key" class="mb-6" data-test="staff-notice">
            <flux:callout.heading>{{ $notice }}</flux:callout.heading>
            <flux:callout.text>{{ __('vet.staff.temp_password_note') }}</flux:callout.text>
            <x-slot name="controls">
                <flux:button icon="x-mark" variant="ghost" wire:click="dismissNotice" :aria-label="__('vet.common.clear')" />
            </x-slot>
        </flux:callout>
    @endif

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('vet.staff.name') }}</flux:table.column>
            <flux:table.column>{{ __('vet.staff.role') }}</flux:table.column>
            <flux:table.column>{{ __('vet.staff.status') }}</flux:table.column>
            <flux:table.column>{{ __('vet.staff.two_factor') }}</flux:table.column>
            <flux:table.column>{{ __('vet.staff.last_login') }}</flux:table.column>
            <flux:table.column>{{ __('vet.common.actions') }}</flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @foreach ($this->users as $user)
                <flux:table.row :key="$user->id">
                    <flux:table.cell>
                        <div class="font-medium">{{ $user->name }}</div>
                        <div class="text-xs text-zinc-500">{{ $user->email }}</div>
                    </flux:table.cell>
                    <flux:table.cell>{{ __('vet.roles.'.$user->role->value) }}</flux:table.cell>
                    <flux:table.cell>
                        @if (! $user->active)
                            <flux:badge color="zinc" size="sm">{{ __('vet.common.inactive') }}</flux:badge>
                        @elseif ($user->isLocked())
                            <flux:badge color="red" size="sm">{{ __('vet.staff.locked') }}</flux:badge>
                        @else
                            <flux:badge color="green" size="sm">{{ __('vet.common.active') }}</flux:badge>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $user->two_factor_confirmed_at ? __('vet.common.yes') : __('vet.common.no') }}</flux:table.cell>
                    <flux:table.cell>{{ $user->last_login_at?->format('j M Y H:i') ?? __('vet.staff.never') }}</flux:table.cell>
                    <flux:table.cell>
                        <div class="flex flex-nowrap items-center gap-1.5 whitespace-nowrap">
                            <flux:button size="xs" icon="key" wire:click="resetPassword('{{ $user->id }}')" wire:confirm="{{ __('vet.staff.reset_password') }}?">
                                {{ __('vet.staff.reset_password') }}
                            </flux:button>
                            @if ($user->isLocked())
                                <flux:button size="xs" icon="lock-open" wire:click="unlock('{{ $user->id }}')">{{ __('vet.staff.unlock') }}</flux:button>
                            @endif
                            @if ($user->id !== auth()->id())
                                <flux:button size="xs" :variant="$user->active ? 'danger' : 'filled'" wire:click="toggleActive('{{ $user->id }}')"
                                    wire:confirm="{{ $user->active ? __('vet.staff.deactivate') : __('vet.staff.reactivate') }} {{ $user->name }}?">
                                    {{ $user->active ? __('vet.staff.deactivate') : __('vet.staff.reactivate') }}
                                </flux:button>
                            @endif
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforeach
        </flux:table.rows>
    </flux:table>

    <flux:modal name="add-staff" class="md:w-96">
        <form wire:submit="create" class="space-y-6">
            <flux:heading size="lg">{{ __('vet.staff.add') }}</flux:heading>
            <flux:input wire:model="name" :label="__('vet.staff.name')" required autocomplete="off" />
            <flux:input wire:model="email" type="email" :label="__('vet.staff.email')" required autocomplete="off" />
            <flux:select wire:model="role" :label="__('vet.staff.role')">
                @foreach ($this->roles as $value => $label)
                    <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('vet.common.cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('vet.common.save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
