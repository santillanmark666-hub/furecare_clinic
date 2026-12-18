@php
    $clinicName = $settings?->clinic_name ?? $branch?->name ?? config('app.name');
    $address = $settings?->address ?? $branch?->address;
    $phone = $settings?->contact_phone ?? $branch?->phone;
    $email = $branch?->email;
    // +639170000000 → +63 917 000 0000
    $phoneDisplay = \App\Support\PhoneNumber::display($phone);
    $facebook = config('vet.clinic.facebook');

    $icons = [
        'CONSULT' => '<path d="M6 3v6a4 4 0 0 0 8 0V3"/><path d="M10 13v3a5 5 0 0 0 10 0v-2"/><circle cx="20" cy="12" r="2"/>',
        'VACCINE' => '<path d="m18 2 4 4"/><path d="m17 7 3-3"/><path d="M19 9 8.7 19.3a1 1 0 0 1-1.4 0l-2.6-2.6a1 1 0 0 1 0-1.4L15 5"/><path d="m9 11 4 4"/><path d="m5 19-3 3"/>',
        'DEWORMING' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'PARASITE' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>',
        'SURGERY' => '<circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M20 4 8.1 15.9"/><path d="M14.5 14.5 20 20"/><path d="M8.1 8.1 12 12"/>',
        'LAB' => '<path d="M9 2h6"/><path d="M10 2v7L4.5 19a2 2 0 0 0 1.8 3h11.4a2 2 0 0 0 1.8-3L14 9V2"/><path d="M7 15h10"/>',
    ];
    $defaultIcon = '<circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/>';
    $svg = fn (string $paths) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$paths.'</svg>';
    $paw = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><ellipse cx="6" cy="9" rx="2.2" ry="2.8"/><ellipse cx="10" cy="5.5" rx="2.2" ry="2.8"/><ellipse cx="14" cy="5.5" rx="2.2" ry="2.8"/><ellipse cx="18" cy="9" rx="2.2" ry="2.8"/><path d="M12 11c-3.3 0-6 3.6-6 6.2 0 1.8 1.4 2.8 3 2.8 1.2 0 2-.6 3-.6s1.8.6 3 .6c1.6 0 3-1 3-2.8C18 14.6 15.3 11 12 11z"/></svg>';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $clinicName }} – Veterinary clinic</title>
    <meta name="description" content="{{ $clinicName }}. {{ $settings?->website_tagline }}">
    <meta name="robots" content="noindex">
    <link rel="icon" href="{{ asset('images/logo-64.png') }}" type="image/png">
    <link rel="stylesheet" href="{{ asset('css/landing.css') }}?v=8">
</head>
<body>
    @unless (app()->isProduction())
        <div class="demo-banner" role="note">Demo site: all pet and owner records are fake and no real messages are sent.</div>
    @endunless

    <header class="site-header">
        <div class="wrap header-inner">
            <a class="brand" href="{{ route('home') }}">
                <img class="brand-logo" src="{{ asset('images/logo-128.png') }}" alt="" width="44" height="44">
                <span>{{ $clinicName }}</span>
            </a>
            <nav class="nav" aria-label="Main">
                @if ($announcements->isNotEmpty())<a href="#announcements">Announcements</a>@endif
                <a href="#services">Services</a>
                <a href="#branches">Branches</a>
                <a href="#hours">Hours</a>
                <a href="#contact">Contact</a>
                <a class="btn btn-small btn-outline" href="{{ route('login') }}">Staff log in</a>
            </nav>
        </div>
    </header>

    <main>
        <section class="hero">
            <div class="wrap hero-inner">
                <div class="hero-text">
                    <p class="eyebrow">Veterinary clinic</p>
                    <h1>{{ $settings?->website_headline ?? $clinicName }}</h1>
                    @if ($settings?->website_tagline)
                        <p class="lead">{{ $settings->website_tagline }}</p>
                    @endif
                    <div class="hero-actions">
                        @if ($phone)
                            <a class="btn" href="tel:{{ $phone }}">Call {{ $phoneDisplay }}</a>
                        @endif
                        <a class="btn btn-ghost" href="{{ route('booking.create') }}">Request an appointment</a>
                        <a class="btn btn-ghost" href="#hours">See opening hours</a>
                    </div>
                    <p class="note"><a href="{{ route('booking.create') }}">Request an appointment online</a>. The clinic will text you to confirm.</p>
                </div>
                <div class="hero-art">
                    <div class="blob" aria-hidden="true"></div>
                    <img class="hero-logo" src="{{ asset('images/logo.png') }}" alt="{{ $clinicName }} logo" width="320" height="320">
                    <div class="hero-paw">{!! $paw !!}</div>
                </div>
            </div>
        </section>

        @if ($announcements->isNotEmpty())
            <section id="announcements" class="section section-announce" aria-labelledby="ann-h">
                <div class="wrap">
                    <h2 id="ann-h">{{ __('announcements.public_heading') }}</h2>
                    <div class="announce-list">
                        @foreach ($announcements as $a)
                            {{-- The whole card opens the details window; the picture itself is not a link. --}}
                            <button type="button" class="announce announce-{{ strtolower($a->kind) }}" data-open-dialog="ann-{{ $a->id }}" aria-haspopup="dialog">
                                @if ($a->image_path)
                                    <img src="{{ route('announcements.image', $a) }}" alt="{{ $a->image_alt ?: $a->title }}" loading="lazy">
                                @endif
                                <span class="announce-text">
                                    <span class="announce-tag">{{ __('announcements.kinds.'.$a->kind) }}@if ($a->branch) · {{ $a->branch->address }}@endif</span>
                                    <span class="announce-title">{{ $a->title }}</span>
                                    @if ($a->body)<span class="announce-body">{{ \Illuminate\Support\Str::limit($a->body, 160) }}</span>@endif
                                    <span class="announce-more">{{ __('announcements.read_more') }} &rarr;</span>
                                </span>
                            </button>

                            <dialog id="ann-{{ $a->id }}" class="announce-dialog kind-{{ strtolower($a->kind) }}" aria-labelledby="ann-{{ $a->id }}-title">
                                <form method="dialog" class="announce-dialog-close"><button type="submit" aria-label="{{ __('announcements.close') }}">&times;</button></form>
                                @if ($a->image_path)
                                    <div class="announce-dialog-media">
                                        <img src="{{ route('announcements.image', $a) }}" alt="{{ $a->image_alt ?: $a->title }}" draggable="false">
                                    </div>
                                @endif
                                <div class="announce-dialog-body">
                                    <span class="announce-pill">{{ __('announcements.kinds.'.$a->kind) }}</span>
                                    <h3 id="ann-{{ $a->id }}-title">{{ $a->title }}</h3>
                                    @if ($a->body)<p class="announce-dialog-text">{!! nl2br(e($a->body)) !!}</p>@endif
                                    <ul class="announce-meta">
                                        <li><span aria-hidden="true">📍</span><span><small>{{ __('announcements.branch') }}</small>{{ $a->branch?->address ?? __('announcements.all_branches') }}</span></li>
                                        @if ($a->show_from)<li><span aria-hidden="true">📅</span><span><small>{{ __('announcements.posted') }}</small>{{ $a->show_from->format('j F Y') }}</span></li>@endif
                                        @if ($a->show_until)<li><span aria-hidden="true">⏳</span><span><small>{{ __('announcements.show_until') }}</small>{{ $a->show_until->format('j F Y') }}</span></li>@endif
                                    </ul>
                                    <div class="announce-actions">
                                        @if ($phone)<a class="btn" href="tel:{{ $phone }}">{{ __('announcements.call') }}</a>@endif
                                        @if ($a->kind !== 'CLOSURE')<a class="btn btn-outline" href="{{ route('booking.create', $a->branch_id ? ['branch' => $a->branch_id] : []) }}">{{ __('announcements.book') }}</a>@endif
                                    </div>
                                </div>
                            </dialog>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        @if ($services->isNotEmpty())
            <section id="services" class="section">
                <div class="wrap">
                    <h2>Our services</h2>
                    <p class="section-lead">Everything your pet needs, from the first shots to senior check-ups.</p>
                    <div class="grid">
                        @foreach ($services as $service)
                            <article class="card">
                                <span class="card-icon">{!! $svg($icons[$service->category->value] ?? $defaultIcon) !!}</span>
                                <h3>{{ $service->name }}</h3>
                                @if ($service->public_description)
                                    <p>{{ $service->public_description }}</p>
                                @endif
                            </article>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        @if ($branches->isNotEmpty())
            <section id="branches" class="section">
                <div class="wrap">
                    <h2>Our branches</h2>
                    <p class="section-lead">Visit or call the branch nearest you.</p>
                    <div class="grid">
                        @foreach ($branches as $b)
                            <article class="card branch-card">
                                <h3>{{ $b->address }}</h3>
                                @if ($b->phone)<p><a class="branch-phone" href="tel:{{ $b->phone }}">{{ \App\Support\PhoneNumber::display($b->phone) }}</a></p>@endif
                                @if ($b->email)<p><a href="mailto:{{ $b->email }}">{{ $b->email }}</a></p>@endif
                                <p><a class="branch-book" href="{{ route('booking.create', ['branch' => $b->id]) }}">{{ __('appointments.booking.book_here') }} &rarr;</a></p>
                            </article>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        <section id="hours" class="section section-tint">
            <div class="wrap split">
                <div>
                    <h2>Opening hours</h2>
                    @if ($hours)
                        <table class="hours">
                            @foreach ($hours as $row)
                                <tr><th scope="row">{{ $row['days'] }}</th><td>{{ $row['time'] }}</td></tr>
                            @endforeach
                        </table>
                    @else
                        <p class="note">Please call us for our opening hours.</p>
                    @endif
                    @if ($settings?->website_holiday_note)
                        <p class="note">{{ $settings->website_holiday_note }}</p>
                    @endif
                </div>
                <div id="contact">
                    <h2>Visit or contact us</h2>
                    <ul class="contact">
                        @if ($address)
                            <li><span class="label">Address</span>{{ $address }}</li>
                        @endif
                        @if ($phone)
                            <li><span class="label">Main branch</span><a href="tel:{{ $phone }}">{{ $phoneDisplay }}</a></li>
                        @endif
                        @if ($email)
                            <li><span class="label">Email</span><a href="mailto:{{ $email }}">{{ $email }}</a></li>
                        @endif
                        @if ($facebook)
                            <li><span class="label">Facebook</span><a href="{{ $facebook }}" rel="noopener" target="_blank">Furcare Veterinary Clinic</a></li>
                        @endif
                    </ul>
                </div>
            </div>
        </section>

        <section class="section">
            <div class="wrap privacy">
                <h2>Your pet's records are safe with us</h2>
                <p>We keep your and your pet's details private, as required by the Data Privacy Act of 2012 (RA 10173). Only clinic staff who need them can see medical records, and every view is logged. Ask us anytime for a copy of your records or to update your details.</p>
            </div>
        </section>
    </main>

    <footer class="site-footer">
        <div class="wrap footer-inner">
            <span>&copy; {{ now()->year }} {{ $clinicName }}</span>
            <span>@if ($facebook)<a href="{{ $facebook }}" rel="noopener" target="_blank">Facebook</a> · @endif<a href="{{ route('login') }}">Staff log in</a></span>
        </div>
    </footer>
    <script>
        // Announcement cards open their details window; a click on the dark backdrop closes it.
        document.querySelectorAll('[data-open-dialog]').forEach(function (card) {
            card.addEventListener('click', function () {
                var d = document.getElementById(card.dataset.openDialog);
                if (d && d.showModal) { d.showModal(); }
            });
        });
        document.querySelectorAll('dialog.announce-dialog').forEach(function (d) {
            d.addEventListener('click', function (e) { if (e.target === d) { d.close(); } });
        });
    </script>
</body>
</html>
