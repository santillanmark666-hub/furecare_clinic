@php
    $clinicName = $settings?->clinic_name ?? $branch?->name ?? config('app.name');
    $phone = $settings?->contact_phone ?? $branch?->phone;
    $paw = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><ellipse cx="6" cy="9" rx="2.2" ry="2.8"/><ellipse cx="10" cy="5.5" rx="2.2" ry="2.8"/><ellipse cx="14" cy="5.5" rx="2.2" ry="2.8"/><ellipse cx="18" cy="9" rx="2.2" ry="2.8"/><path d="M12 11c-3.3 0-6 3.6-6 6.2 0 1.8 1.4 2.8 3 2.8 1.2 0 2-.6 3-.6s1.8.6 3 .6c1.6 0 3-1 3-2.8C18 14.6 15.3 11 12 11z"/></svg>';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('appointments.booking.title') }} – {{ $clinicName }}</title>
    <meta name="robots" content="noindex">
    <link rel="stylesheet" href="{{ asset('css/landing.css') }}?v=9">
</head>
<body>
    @unless (app()->isProduction())
        <div class="demo-banner" role="note">Demo site: requests sent here only reach the demo clinic, and no real SMS is sent.</div>
    @endunless

    <header class="site-header">
        <div class="wrap header-inner">
            <a class="brand" href="{{ route('home') }}">
                <img class="brand-logo" src="{{ asset('images/logo-128.png') }}" alt="" width="44" height="44">
                <span>{{ $clinicName }}</span>
            </a>
            <nav class="nav" aria-label="Main">
                <a href="{{ route('home') }}">Home</a>
            </nav>
        </div>
    </header>

    <main class="section">
        <div class="wrap booking">
            @if (! empty($thanks))
                <div class="thanks-card" data-test="booking-thanks">
                    <div class="thanks-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
                    </div>
                    <h1>{{ __('appointments.booking.thanks_title') }}</h1>
                    <p class="lead">{{ __('appointments.booking.thanks', ['mobile' => session('booking_mobile', __('appointments.booking.mobile'))]) }}</p>

                    <ol class="thanks-steps">
                        @foreach (__('appointments.booking.thanks_steps') as $i => $step)
                            <li><span class="thanks-step-no">{{ $i + 1 }}</span><span>{{ $step }}</span></li>
                        @endforeach
                    </ol>

                    <div class="thanks-actions">
                        <a class="btn btn-outline" href="{{ route('home') }}">← {{ __('appointments.booking.back_home') }}</a>
                        @if ($phone)
                            <a class="btn" href="tel:{{ $phone }}">{{ __('appointments.booking.call', ['phone' => \App\Support\PhoneNumber::display($phone)]) }}</a>
                        @endif
                    </div>
                    @if ($phone)
                        <p class="thanks-note">{{ __('appointments.booking.emergency') }}</p>
                    @endif
                </div>
            @else
                <h1>{{ __('appointments.booking.title') }}</h1>
                <p class="lead">{{ __('appointments.booking.intro') }}</p>

                @if ($errors->any())
                    <div class="form-errors" role="alert">
                        <ul>
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form method="POST" action="{{ route('booking.store') }}" class="form" novalidate>
                    @csrf
                    <div class="hp" aria-hidden="true">
                        <label for="website">{{ __('appointments.booking.website') }}</label>
                        <input id="website" name="website" type="text" tabindex="-1" autocomplete="off">
                    </div>

                    <label class="booking-branch">{{ __('appointments.booking.branch') }} *
                        <select name="branch_id" required>
                            @if ($branches->count() > 1)
                                <option value="">{{ __('appointments.booking.choose_branch') }}</option>
                            @endif
                            @foreach ($branches as $b)
                                <option value="{{ $b->id }}" @selected($chosenBranch === $b->id)>{{ $b->address ?: $b->name }}@if ($b->phone) · {{ \App\Support\PhoneNumber::display($b->phone) }}@endif</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="form-grid">
                        <label>{{ __('appointments.booking.owner_name') }} *
                            <input name="owner_name" value="{{ old('owner_name') }}" required maxlength="120" autocomplete="name">
                        </label>
                        <label>{{ __('appointments.booking.mobile') }} *
                            <input name="mobile" value="{{ old('mobile') }}" required inputmode="tel" autocomplete="tel" placeholder="0917 123 4567">
                        </label>
                        <label>{{ __('appointments.booking.email') }}
                            <input name="email" type="email" value="{{ old('email') }}" autocomplete="email">
                        </label>
                        <label>{{ __('appointments.booking.pet_name') }} *
                            <input name="pet_name" value="{{ old('pet_name') }}" required maxlength="80">
                        </label>
                        <label>{{ __('appointments.booking.species') }}
                            <select name="species">
                                <option value="">—</option>
                                @foreach (\App\Enums\Species::cases() as $species)
                                    <option value="{{ $species->value }}" @selected(old('species') === $species->value)>{{ __('owners.species.'.$species->value) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>{{ __('appointments.booking.preferred_date') }}
                            <input name="preferred_date" type="date" value="{{ old('preferred_date') }}" min="{{ today()->toDateString() }}" max="{{ now()->addMonths(3)->subDay()->toDateString() }}">
                        </label>
                        <label>{{ __('appointments.booking.preferred_time') }}
                            <select name="preferred_time">
                                @foreach (__('appointments.booking.times') as $value => $label)
                                    <option value="{{ $value }}" @selected(old('preferred_time', 'ANY') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <label>{{ __('appointments.booking.reason') }}
                        <textarea name="reason" rows="3" maxlength="500">{{ old('reason') }}</textarea>
                    </label>

                    <details class="privacy-notice" open>
                        <summary>{{ __('appointments.booking.privacy') }}</summary>
                        <p>{!! nl2br(e($settings?->privacy_notice_text ?? __('vet.privacy.default_notice'))) !!}</p>
                    </details>

                    <label class="check"><input type="checkbox" name="consent_data" value="1" @checked(old('consent_data')) required> {{ __('appointments.booking.consent_data') }} *</label>
                    <label class="check"><input type="checkbox" name="consent_reminders" value="1" @checked(old('consent_reminders'))> {{ __('appointments.booking.consent_reminders') }}</label>

                    <button class="btn" type="submit">{{ __('appointments.booking.submit') }}</button>
                </form>
            @endif
        </div>
    </main>

    <footer class="site-footer">
        <div class="wrap">© {{ date('Y') }} {{ $clinicName }}</div>
    </footer>
</body>
</html>
