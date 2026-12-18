{{--
    Searchable picker for long lists (products, medicines, services, lab templates).
    Type to filter: every word typed must appear in the option. Arrow keys move,
    Enter picks, Esc closes. Bound to a Livewire property like wire:model.

    <x-search-select model="rxItemId" live :label="..." :placeholder="..." :options="[id => label, ...]" />
--}}
@props([
    'model',
    'options' => [],
    'label' => null,
    'placeholder' => null,
    'live' => false,
    'disabled' => false,
    'size' => null,
    // Label for an empty choice (picking it clears the value); leave null when a choice is required.
    'none' => null,
])
@php
    $listId = 'ss-'.md5($model);
    $placeholder ??= __('vet.search_select.placeholder');
    $small = $size === 'sm';
@endphp

<flux:field {{ $attributes->only('class') }}>
    @if ($label)
        <flux:label>{{ $label }}</flux:label>
    @endif

    <div
        class="relative"
        x-data="{
            value: $wire.$entangle(@js($model), @js((bool) $live)),
            open: false,
            typing: false,
            q: '',
            active: -1,
            disabled: @js((bool) $disabled),
            items() { return [...this.$refs.list.querySelectorAll('[data-value]')] },
            selectedLabel() {
                if (this.value === null || this.value === undefined || this.value === '') return '';
                const el = this.items().find(i => i.dataset.value === String(this.value));
                return el ? el.dataset.label : '';
            },
            matches(el) {
                if (! this.typing) return true;
                const text = el.dataset.label.toLowerCase();
                return this.q.toLowerCase().split(/\s+/).filter(Boolean).every(w => text.includes(w));
            },
            visible() { return this.items().filter(i => this.matches(i)) },
            show() {
                if (this.disabled || this.open) return;
                // Start with an empty box; the current choice shows as the hint text.
                this.open = true; this.typing = false; this.active = -1; this.q = '';
            },
            close() { this.open = false; this.typing = false; this.q = this.selectedLabel(); },
            choose(el) { this.value = el.dataset.value; this.close(); },
            move(step) {
                if (! this.open) { this.show(); }
                const list = this.visible();
                if (! list.length) return;
                this.active = (this.active + step + list.length) % list.length;
                list[this.active].scrollIntoView({ block: 'nearest' });
            },
            pick() {
                const list = this.visible();
                const el = list[this.active] ?? (list.length === 1 ? list[0] : null);
                if (el) this.choose(el);
            },
            isActive(el) { return this.active >= 0 && this.visible()[this.active] === el },
        }"
        x-init="q = selectedLabel(); $watch('value', () => { if (! open) q = selectedLabel() })"
        x-on:click.outside="if (open) close()"
    >
        <div class="relative">
            <input
                type="text"
                x-ref="input"
                x-model="q"
                role="combobox"
                aria-autocomplete="list"
                aria-controls="{{ $listId }}"
                :aria-expanded="open"
                autocomplete="off"
                :placeholder="(open && selectedLabel()) ? selectedLabel() : @js($placeholder)"
                @disabled($disabled)
                x-on:focus="show()"
                x-on:click="show()"
                x-on:input="typing = true; open = true; active = 0"
                x-on:keydown.down.prevent="move(1)"
                x-on:keydown.up.prevent="move(-1)"
                x-on:keydown.enter="if (open) { $event.preventDefault(); pick() }"
                x-on:keydown.escape="if (open) { $event.preventDefault(); $event.stopPropagation(); close() }"
                x-on:keydown.tab="if (open) close()"
                class="{{ $small ? 'h-8 text-sm' : 'h-10 text-base sm:text-sm' }} block w-full rounded-lg border border-zinc-200 border-b-zinc-300/80 bg-white ps-9 pe-9 text-zinc-700 shadow-xs placeholder-zinc-400 focus:outline-none focus:ring-2 focus:ring-zinc-900/15 disabled:cursor-not-allowed disabled:opacity-75 dark:border-white/10 dark:bg-white/10 dark:text-zinc-200 dark:placeholder-zinc-400"
            />
            <flux:icon.magnifying-glass variant="micro" class="pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-zinc-400" />
            <flux:icon.chevron-up-down variant="micro" class="pointer-events-none absolute end-3 top-1/2 -translate-y-1/2 text-zinc-400" />
        </div>

        <ul
            id="{{ $listId }}"
            x-ref="list"
            role="listbox"
            x-show="open"
            x-cloak
            class="absolute z-50 mt-1 max-h-64 w-full overflow-auto rounded-lg border border-zinc-200 bg-white py-1 text-sm shadow-lg dark:border-zinc-600 dark:bg-zinc-800"
        >
            @if ($none !== null)
                <li role="option" data-value="" data-label="{{ $none }}" x-show="matches($el)" x-on:mousedown.prevent="choose($el)" :class="isActive($el) ? 'bg-zinc-100 dark:bg-zinc-700' : ''" class="cursor-pointer px-3 py-2 text-zinc-500 hover:bg-zinc-100 dark:hover:bg-zinc-700">{{ $none }}</li>
            @endif
            @foreach ($options as $value => $text)
                <li
                    wire:key="{{ $listId }}-{{ $value }}"
                    role="option"
                    data-value="{{ $value }}"
                    data-label="{{ $text }}"
                    x-show="matches($el)"
                    :aria-selected="String(value ?? '') === @js((string) $value)"
                    x-on:mousedown.prevent="choose($el)"
                    :class="isActive($el) ? 'bg-zinc-100 dark:bg-zinc-700' : ''"
                    class="cursor-pointer px-3 py-2 text-zinc-800 hover:bg-zinc-100 aria-selected:font-semibold dark:text-zinc-100 dark:hover:bg-zinc-700"
                >{{ $text }}</li>
            @endforeach
            <li x-show="visible().length === 0" class="px-3 py-2 text-zinc-500">
                {{ __('vet.search_select.none') }} “<span x-text="q"></span>”
            </li>
        </ul>
    </div>

    <flux:error :name="$model" />
</flux:field>
