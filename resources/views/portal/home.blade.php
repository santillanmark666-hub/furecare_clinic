<x-portal.layout :title="__('portal.title')">
    <div class="top">
        <h1>{{ __('portal.hello', ['name' => $owner->full_name]) }}</h1>
        <form method="POST" action="{{ route('portal.logout') }}">@csrf<button class="link" type="submit">{{ __('portal.sign_out') }}</button></form>
    </div>

    @php($notices = \App\Models\Announcement::query()->visibleNow()->limit(3)->get())
    @foreach ($notices as $n)
        <section class="panel" style="border-inline-start:6px solid #d71920" aria-label="{{ __('announcements.public_heading') }}">
            <strong>{{ $n->title }}</strong>
            @if ($n->body)<p>{!! nl2br(e($n->body)) !!}</p>@endif
            @if ($n->image_path)<a href="{{ route('announcements.image', $n) }}" target="_blank" rel="noopener"><img src="{{ route('announcements.image', $n) }}" alt="{{ $n->image_alt ?: $n->title }}" style="max-width:100%;border-radius:.5rem" loading="lazy"></a>@endif
        </section>
    @endforeach

    <section class="panel" aria-labelledby="pets-h">
        <h2 id="pets-h">{{ __('portal.my_pets') }}</h2>
        @forelse ($pets as $pet)
            @php($c = $care[$pet->id])
            <div class="row">
                <div>
                    <a href="{{ route('portal.pet', $pet->id) }}"><strong>{{ $pet->name }}</strong></a>
                    <span class="muted">{{ $pet->speciesLabel() }}</span>
                    @if ($c->nextDueName && $c->nextDueDate)
                        <div class="muted">{{ __('portal.next_due', ['name' => $c->nextDueName, 'date' => $c->nextDueDate->format('j M Y')]) }}</div>
                    @endif
                </div>
                <span class="pill {{ ['up_to_date' => 'ok', 'due_soon' => 'warn', 'overdue' => 'bad'][$c->vaccineStatus] ?? '' }}">{{ __('portal.status.'.$c->vaccineStatus) }}</span>
            </div>
        @empty
            <p class="muted">{{ __('portal.no_pets') }}</p>
        @endforelse
    </section>

    <section class="panel" aria-labelledby="appt-h">
        <h2 id="appt-h">{{ __('portal.upcoming') }}</h2>
        @forelse ($appointments as $a)
            <div class="row">
                <div>
                    <strong>{{ $a->starts_at->format('D j M Y, g:i A') }}</strong>
                    <span class="muted">{{ $a->pet?->name }}{{ $a->serviceType ? ' · '.$a->serviceType->name : '' }}</span>
                </div>
                @if ($a->starts_at->gte(now()->addHours($cancelHours)))
                    <form method="POST" action="{{ route('portal.cancel', $a->id) }}" onsubmit="return confirm('{{ __('portal.cancel') }}?')">@csrf<button class="link" type="submit">{{ __('portal.cancel') }}</button></form>
                @endif
            </div>
        @empty
            <p class="muted">{{ __('portal.none_upcoming') }}</p>
        @endforelse
        <p class="muted">{{ __('portal.cancel_note', ['hours' => $cancelHours]) }}</p>

        <h3>{{ __('portal.book') }}</h3>
        <p class="muted">{{ __('portal.book_note') }}</p>
        <form method="POST" action="{{ route('portal.request-appointment') }}" class="form">
            @csrf
            <div class="form-grid">
                <label>{{ __('portal.pet') }}
                    <select name="pet_id">
                        @foreach ($pets as $pet)<option value="{{ $pet->id }}">{{ $pet->name }}</option>@endforeach
                        <option value="">{{ __('portal.other_pet') }}</option>
                    </select>
                </label>
                <label>{{ __('portal.other_pet') }}<input name="pet_name" maxlength="120"></label>
                <label>{{ __('portal.preferred_date') }}<input type="date" name="preferred_date" min="{{ today()->toDateString() }}" required></label>
                <label>{{ __('portal.preferred_time') }}
                    <select name="preferred_time"><option value="">{{ __('portal.any_time') }}</option><option value="MORNING">{{ __('portal.morning') }}</option><option value="AFTERNOON">{{ __('portal.afternoon') }}</option></select>
                </label>
            </div>
            <label>{{ __('portal.reason') }}<textarea name="reason" rows="2" maxlength="500"></textarea></label>
            <button class="btn" type="submit">{{ __('portal.send_request') }}</button>
        </form>
    </section>

    <section class="panel" aria-labelledby="inv-h">
        <h2 id="inv-h">{{ __('portal.invoices') }}</h2>
        @forelse ($invoices as $inv)
            <div class="row">
                <div>
                    <strong>{{ $inv->number }}</strong> <span class="muted">{{ $inv->issued_at?->format('j M Y') }}{{ $inv->pet ? ' · '.$inv->pet->name : '' }}</span>
                    <div class="muted">{{ \App\Services\Billing\Money::format($inv->total) }} · {{ __('portal.balance') }}: {{ \App\Services\Billing\Money::format($inv->balance) }}</div>
                </div>
                <div>
                    <a href="{{ route('portal.invoice', $inv->id) }}">{{ __('portal.download') }}</a>
                    @if ($online && $inv->balance > 0)
                        <form method="POST" action="{{ route('portal.pay', $inv->id) }}" style="display:inline">@csrf<button class="link" type="submit">{{ __('portal.pay_online') }}</button></form>
                    @endif
                </div>
            </div>
        @empty
            <p class="muted">{{ __('portal.no_invoices') }}</p>
        @endforelse
    </section>

    <section class="panel" aria-labelledby="contact-h">
        <h2 id="contact-h">{{ __('portal.contact') }}</h2>
        <form method="POST" action="{{ route('portal.profile') }}" class="form">
            @csrf
            <p class="muted">{{ __('portal.mobile_note') }}</p>
            <div class="form-grid">
                <label>{{ __('portal.email') }}<input type="email" name="email" value="{{ old('email', $owner->email) }}" maxlength="255"></label>
                <label>{{ __('portal.address') }}<input name="address" value="{{ old('address', $owner->address) }}" maxlength="255"></label>
                <label>{{ __('portal.channel') }}
                    <select name="preferred_channel">@foreach (__('portal.channels') as $k => $v)<option value="{{ $k }}" @selected(($owner->preferred_channel?->value ?? $owner->preferred_channel) === $k)>{{ $v }}</option>@endforeach</select>
                </label>
            </div>
            <label style="display:flex;gap:.5rem;align-items:center"><input type="checkbox" name="reminders" value="1" style="width:auto" @checked($owner->hasConsent(\App\Enums\ConsentType::REMINDERS))> {{ __('portal.reminders') }}</label>
            <button class="btn" type="submit">{{ __('portal.save') }}</button>
        </form>
    </section>
</x-portal.layout>
