<x-portal.layout :title="$pet->name">
    <div class="top">
        <h1>{{ $pet->name }} <span class="muted">{{ $pet->speciesLabel() }}</span></h1>
        <a href="{{ route('portal.home') }}">← {{ __('portal.back') }}</a>
    </div>

    <section class="panel" aria-labelledby="vac-h">
        <h2 id="vac-h">{{ __('portal.vaccine_history') }}</h2>
        <p><a class="btn btn-small" href="{{ route('portal.certificate', $pet->id) }}">{{ __('portal.certificate') }}</a></p>
        @forelse ($care as $r)
            <div class="row">
                <div><strong>{{ $r->vaccineProduct?->name ?? ucfirst(strtolower($r->kind->value)) }}</strong>
                    <span class="muted">{{ __('portal.given') }} {{ $r->given_at->format('j M Y') }}</span></div>
                <span class="muted">{{ $r->next_due_date && ! $r->no_follow_up ? __('portal.due').' '.$r->next_due_date->format('j M Y') : '' }}</span>
            </div>
        @empty
            <p class="muted">{{ __('portal.no_care') }}</p>
        @endforelse
    </section>

    <section class="panel" aria-labelledby="visits-h">
        <h2 id="visits-h">{{ __('portal.visits') }}</h2>
        <p class="muted">{{ __('portal.visits_note') }}</p>
        @forelse ($visits as $v)
            <div class="row">
                <div>
                    <strong>{{ $v->started_at->format('j M Y') }}</strong> <span class="muted">{{ $v->reason }} · {{ __('portal.vet') }}: {{ $v->vet?->name }}</span>
                    @if ($v->diagnoses->isNotEmpty())
                        <div class="muted">{{ __('portal.diagnosis') }}: {{ $v->diagnoses->pluck('text')->join('; ') }}</div>
                    @endif
                </div>
            </div>
        @empty
            <p class="muted">{{ __('portal.no_visits') }}</p>
        @endforelse
    </section>

    <section class="panel" aria-labelledby="labs-h">
        <h2 id="labs-h">{{ __('portal.lab_reports') }}</h2>
        @forelse ($labReports as $f)
            <div class="row"><div>{{ $f->title ?? $f->file_name }} <span class="muted">{{ $f->document_date?->format('j M Y') }}</span></div>
                <a href="{{ route('portal.file', $f->id) }}">{{ __('portal.download') }}</a></div>
        @empty
            <p class="muted">{{ __('portal.no_labs') }}</p>
        @endforelse
    </section>
</x-portal.layout>
