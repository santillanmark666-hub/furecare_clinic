<?php

use App\Enums\AccessAction;
use App\Models\Branch;
use App\Models\User;
use App\Services\AccessLogger;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Branches (SPEC 6.11): admins add or edit branches, close or reopen them, and choose which branches each
 * staff member can work in. Settings for a new branch are created with defaults the first time it is used.
 */
new #[Title('Branches')] class extends Component {
    public ?string $branchId = null;

    /** @var array{name: string, address: string, phone: string, email: string} */
    public array $form = ['name' => '', 'address' => '', 'phone' => '', 'email' => ''];

    /** @var array<string, list<string>> user id => branch ids */
    public array $assign = [];

    public function mount(): void
    {
        $this->authorize('staff.manage');
        $this->loadAssignments();
    }

    /** @return Collection<int, Branch> */
    #[Computed]
    public function branches(): Collection
    {
        return Branch::query()->orderBy('created_at')->get();
    }

    /** @return Collection<int, User> */
    #[Computed]
    public function staff(): Collection
    {
        return User::query()->where('active', true)->whereIn('role', ['ADMIN', 'VET', 'FRONT_DESK'])->orderBy('name')->get();
    }

    private function loadAssignments(): void
    {
        $all = Branch::query()->pluck('id')->all();
        $this->assign = User::query()->where('active', true)->get()
            ->mapWithKeys(fn (User $u) => [$u->id => empty($u->branch_ids) ? $all : array_values($u->branch_ids)])->all();
    }

    public function edit(?string $id = null): void
    {
        $this->authorize('staff.manage');
        $branch = $id ? Branch::query()->findOrFail($id) : null;
        $this->branchId = $branch?->id;
        $this->form = ['name' => $branch->name ?? '', 'address' => $branch->address ?? '', 'phone' => $branch->phone ?? '', 'email' => $branch->email ?? ''];
        $this->resetValidation();
        Flux::modal('branch')->show();
    }

    public function save(AccessLogger $accessLog): void
    {
        $this->authorize('staff.manage');
        $data = $this->validate([
            'form.name' => ['required', 'string', 'max:120'],
            'form.address' => ['nullable', 'string', 'max:255'],
            'form.phone' => ['nullable', 'string', 'max:30'],
            'form.email' => ['nullable', 'email', 'max:255'],
        ])['form'];

        $branch = $this->branchId ? Branch::query()->findOrFail($this->branchId) : new Branch(['active' => true]);
        $branch->fill(['name' => trim($data['name']), 'address' => $data['address'] ?: null, 'phone' => $data['phone'] ?: null, 'email' => $data['email'] ?: null])->save();
        $accessLog->log($this->branchId ? AccessAction::UPDATE : AccessAction::CREATE, $branch, details: ['entity' => 'branch']);

        unset($this->branches);
        $this->loadAssignments();
        Flux::modal('branch')->close();
        Flux::toast(__('branches.saved'), variant: 'success');
    }

    public function toggle(string $id, AccessLogger $accessLog): void
    {
        $this->authorize('staff.manage');
        $branch = Branch::query()->findOrFail($id);
        if ($branch->active && Branch::query()->where('active', true)->count() <= 1) {
            Flux::toast(__('branches.last_active'), variant: 'danger');

            return;
        }
        $branch->forceFill(['active' => ! $branch->active])->save();
        $accessLog->log(AccessAction::UPDATE, $branch, details: ['entity' => 'branch', 'active' => $branch->active]);
        unset($this->branches);
    }

    public function saveAssignments(AccessLogger $accessLog): void
    {
        $this->authorize('staff.manage');
        $valid = Branch::query()->pluck('id')->all();

        foreach ($this->staff as $user) {
            $picked = array_values(array_intersect($valid, (array) ($this->assign[$user->id] ?? [])));
            if ($picked === []) {
                $this->addError('assign', __('branches.need_one', ['name' => $user->name]));

                return;
            }
            // Everyone ticked on every branch is stored explicitly, so a branch added later is not opened to them by accident.
            if (array_values($user->branch_ids ?? []) !== $picked) {
                $user->forceFill(['branch_ids' => $picked])->save();
                $accessLog->log(AccessAction::UPDATE, $user, details: ['entity' => 'staff branches']);
            }
        }

        unset($this->staff);
        Flux::toast(__('branches.staff_saved'), variant: 'success');
    }
}; ?>

<section class="w-full max-w-4xl space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:heading size="xl" level="1">{{ __('branches.title') }}</flux:heading>
            <flux:text class="mt-1">{{ __('branches.intro') }}</flux:text>
        </div>
        <flux:button variant="primary" icon="plus" wire:click="edit">{{ __('branches.add') }}</flux:button>
    </div>

    <div class="divide-y divide-zinc-100 rounded-xl border border-zinc-200 bg-white dark:divide-zinc-800 dark:border-zinc-700 dark:bg-zinc-900" data-test="branches">
        @foreach ($this->branches as $b)
            <div class="flex flex-wrap items-center justify-between gap-2 p-4" wire:key="b-{{ $b->id }}">
                <div>
                    <div class="font-medium">{{ $b->name }} <flux:badge size="sm" :color="$b->active ? 'green' : 'zinc'">{{ $b->active ? __('branches.active') : __('branches.closed') }}</flux:badge></div>
                    <div class="text-sm text-zinc-500">{{ $b->address }}{{ $b->phone ? ' · '.$b->phone : '' }}</div>
                </div>
                <div class="flex gap-2">
                    <flux:button size="sm" wire:click="edit('{{ $b->id }}')">{{ __('branches.edit') }}</flux:button>
                    <flux:button size="sm" variant="ghost" wire:click="toggle('{{ $b->id }}')">{{ $b->active ? __('branches.switch_off') : __('branches.switch_on') }}</flux:button>
                </div>
            </div>
        @endforeach
    </div>

    <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
        <flux:heading>{{ __('branches.staff_title') }}</flux:heading>
        <flux:text class="mb-3">{{ __('branches.staff_note') }}</flux:text>
        <flux:error name="assign" />
        @php
            // Short column names: "Furcare … – Tagoloan" becomes "Tagoloan"; the first branch without a place name is "Main branch".
            $shortName = fn ($b) => str_contains($b->name, ' – ') ? trim(\Illuminate\Support\Str::afterLast($b->name, ' – ')) : __('branches.main_short');
            $groups = $this->staff->groupBy(fn ($u) => $u->role->value)->sortBy(fn ($g, $role) => array_search($role, ['ADMIN', 'VET', 'FRONT_DESK'], true));
        @endphp
        <form wire:submit="saveAssignments" class="space-y-4">
            <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                <table class="w-full text-sm" data-test="staff-branches">
                    <thead class="bg-zinc-50 text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800/60">
                        <tr>
                            <th scope="col" class="px-4 py-2.5 text-start">{{ __('branches.staff_col') }}</th>
                            @foreach ($this->branches as $b)
                                <th scope="col" class="w-32 px-3 py-2.5 text-center" title="{{ $b->name }}">
                                    {{ $shortName($b) }}
                                    @unless ($b->active) <span class="block text-[10px] font-normal normal-case text-zinc-400">{{ __('branches.closed') }}</span> @endunless
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    @foreach ($groups as $role => $people)
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            <tr class="bg-zinc-50/60 dark:bg-zinc-800/30">
                                <th scope="colgroup" colspan="{{ $this->branches->count() + 1 }}" class="px-4 py-1.5 text-start text-xs font-semibold uppercase tracking-wide text-zinc-600 dark:text-zinc-300">
                                    {{ __('branches.role_groups.'.$role) }} <span class="font-normal text-zinc-400">({{ $people->count() }})</span>
                                </th>
                            </tr>
                            @foreach ($people as $u)
                                <tr wire:key="s-{{ $u->id }}" class="hover:bg-zinc-50/70 dark:hover:bg-zinc-800/40">
                                    <th scope="row" class="px-4 py-2.5 text-start font-medium text-zinc-900 dark:text-white">{{ $u->name }}</th>
                                    @foreach ($this->branches as $b)
                                        <td class="px-3 py-2.5">
                                            <div class="flex justify-center">
                                                <flux:checkbox wire:model="assign.{{ $u->id }}" value="{{ $b->id }}" :aria-label="$u->name.' – '.$b->name" />
                                            </div>
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>
            <div class="flex items-center justify-between gap-3">
                <flux:text size="sm">{{ __('branches.staff_hint') }}</flux:text>
                <flux:button type="submit" variant="primary">{{ __('branches.save') }}</flux:button>
            </div>
        </form>
    </div>

    <flux:modal name="branch" class="w-full max-w-md">
        <form wire:submit="save" class="space-y-4">
            <flux:heading size="lg">{{ $branchId ? __('branches.edit') : __('branches.add') }}</flux:heading>
            <flux:input wire:model="form.name" :label="__('branches.name')" required />
            <flux:input wire:model="form.address" :label="__('branches.address')" />
            <flux:input wire:model="form.phone" :label="__('branches.phone')" />
            <flux:input wire:model="form.email" type="email" :label="__('branches.email')" />
            <flux:button type="submit" variant="primary">{{ __('branches.save') }}</flux:button>
        </form>
    </flux:modal>
</section>
