<?php

use App\Enums\AccessAction;
use App\Models\LabPanelTemplate;
use App\Services\AccessLogger;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Lab templates (SPEC section 5): the clinic enters its own reference ranges per
 * species. Analyte names and units ship with the app; ranges are never hardcoded.
 */
new #[Title('Lab templates')] class extends Component {
    public ?string $templateId = null;

    /** @var array<int, array{low: string|null, high: string|null}> */
    public array $ranges = [];

    public bool $active = true;

    /** Price in pesos, billed when the panel is done (SPEC 6.7). */
    public string $price = '';

    public function mount(): void
    {
        $this->authorize('settings.manage');
        abort_unless(config('vet.lab_panels'), 404);
        $first = $this->templates->first();
        if ($first) {
            $this->choose($first->id);
        }
    }

    /** @return Collection<int, LabPanelTemplate> */
    #[Computed]
    public function templates(): Collection
    {
        return LabPanelTemplate::query()->orderBy('name')->orderBy('species')->get();
    }

    #[Computed]
    public function template(): ?LabPanelTemplate
    {
        return $this->templateId ? LabPanelTemplate::query()->find($this->templateId) : null;
    }

    public function choose(string $id): void
    {
        $template = LabPanelTemplate::query()->findOrFail($id);
        $this->templateId = $template->id;
        $this->active = $template->active;
        $this->price = number_format($template->price / 100, 2, '.', '');
        $this->ranges = collect((array) $template->analytes)
            ->map(fn ($a) => ['low' => isset($a['referenceLow']) ? (string) $a['referenceLow'] : null, 'high' => isset($a['referenceHigh']) ? (string) $a['referenceHigh'] : null])
            ->values()
            ->all();
        $this->resetValidation();
    }

    public function save(AccessLogger $accessLog): void
    {
        $this->authorize('settings.manage');
        $template = $this->template ?? abort(404);

        $this->validate([
            'ranges.*.low' => ['nullable', 'numeric'],
            'ranges.*.high' => ['nullable', 'numeric'],
            'price' => ['nullable', 'numeric', 'min:0'],
        ]);

        $analytes = array_values((array) $template->analytes);
        foreach ($analytes as $i => $analyte) {
            $low = $this->ranges[$i]['low'] ?? null;
            $high = $this->ranges[$i]['high'] ?? null;
            if ($low !== null && $low !== '' && $high !== null && $high !== '' && (float) $low > (float) $high) {
                $this->addError("ranges.$i.high", __('validation.gte.numeric', ['attribute' => __('records.templates.high'), 'value' => $low]));

                return;
            }
            $analytes[$i]['referenceLow'] = $low === null || $low === '' ? null : (float) $low;
            $analytes[$i]['referenceHigh'] = $high === null || $high === '' ? null : (float) $high;
        }

        $template->forceFill(['analytes' => $analytes, 'active' => $this->active, 'price' => \App\Services\Billing\Money::parse($this->price)])->save();
        $accessLog->log(AccessAction::UPDATE, $template, details: ['change' => 'reference_ranges']);
        unset($this->templates, $this->template);
        Flux::toast(__('records.templates.saved'), variant: 'success');
    }
}; ?>

<section class="w-full space-y-6">
    <flux:heading size="xl">{{ __('records.templates.title') }}</flux:heading>
    <flux:text class="max-w-3xl">{{ __('records.templates.intro') }}</flux:text>
    @unless (app()->isProduction())
        <flux:callout variant="warning" icon="beaker">{{ __('records.templates.demo_note') }}</flux:callout>
    @endunless

    <div class="grid gap-6 lg:grid-cols-4">
        <div class="space-y-1">
            @foreach ($this->templates as $t)
                <button type="button" wire:key="t-{{ $t->id }}" wire:click="choose('{{ $t->id }}')"
                    class="block w-full rounded-lg px-3 py-2 text-start text-sm {{ $templateId === $t->id ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'hover:bg-zinc-100 dark:hover:bg-zinc-800' }}">
                    {{ $t->name }} · {{ $t->species ? __('owners.species.'.$t->species->value) : __('records.templates.species_any') }}
                    @unless ($t->active) <span class="opacity-60">(off)</span> @endunless
                </button>
            @endforeach
        </div>

        @if ($this->template)
            <form wire:submit="save" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-4 lg:col-span-3 dark:border-zinc-700 dark:bg-zinc-900">
                <div class="flex items-center justify-between">
                    <flux:heading>{{ $this->template->name }} · {{ $this->template->species ? __('owners.species.'.$this->template->species->value) : __('records.templates.species_any') }}</flux:heading>
                    <flux:switch wire:model="active" :label="__('records.templates.active')" />
                    <div class="w-40"><flux:input wire:model="price" type="number" step="0.01" min="0" size="sm" :label="__('records.templates.price')" /></div>
                </div>
                <table class="w-full text-sm">
                    <thead class="text-xs text-zinc-500"><tr><th class="py-1 text-start">{{ __('records.labs.test') }}</th><th class="text-start">{{ __('records.labs.unit') }}</th><th class="text-start">{{ __('records.templates.low') }}</th><th class="text-start">{{ __('records.templates.high') }}</th></tr></thead>
                    <tbody>
                        @foreach (array_values((array) $this->template->analytes) as $i => $an)
                            <tr wire:key="r-{{ $templateId }}-{{ $i }}">
                                <td class="py-1 pe-2">{{ $an['name'] }}</td>
                                <td class="pe-2 text-zinc-500">{{ $an['unit'] ?? '' }}</td>
                                <td class="pe-2"><flux:input size="sm" inputmode="decimal" wire:model="ranges.{{ $i }}.low" class="w-28" /></td>
                                <td><flux:input size="sm" inputmode="decimal" wire:model="ranges.{{ $i }}.high" class="w-28" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($errors->any()) <flux:text size="sm" class="text-red-600">{{ $errors->first() }}</flux:text> @endif
                <div class="flex justify-end"><flux:button type="submit" variant="primary">{{ __('records.save') }}</flux:button></div>
            </form>
        @endif
    </div>
</section>
