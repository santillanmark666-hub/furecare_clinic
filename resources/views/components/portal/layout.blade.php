@php
    $settings = app(\App\Support\CurrentClinic::class)->settingsOrNull();
    $clinicName = $settings?->clinic_name ?? config('app.name');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? __('portal.title') }} – {{ $clinicName }}</title>
    <meta name="robots" content="noindex">
    <link rel="stylesheet" href="{{ asset('css/landing.css') }}?v=8">
    <style>
        .portal { max-width: 52rem; margin-inline: auto; padding: 1.5rem 0 3rem; display: grid; gap: 1.25rem; }
        .panel { background: #fff; border: 1px solid #e5e7eb; border-radius: .8rem; padding: 1rem 1.25rem; }
        .panel h2 { margin: 0 0 .6rem; font-size: 1.1rem; }
        .row { display: flex; flex-wrap: wrap; gap: .5rem 1rem; justify-content: space-between; align-items: center; padding: .55rem 0; border-top: 1px solid #f1f5f9; }
        .row:first-of-type { border-top: 0; }
        .muted { color: #6b7280; font-size: .9rem; }
        .pill { display: inline-block; padding: .1rem .6rem; border-radius: 999px; font-size: .8rem; background: #e5e7eb; }
        .pill.ok { background: #d1fae5; } .pill.warn { background: #fef3c7; } .pill.bad { background: #fee2e2; }
        .notice { background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: .6rem; padding: .6rem 1rem; }
        .demo { background: #fffbeb; border: 1px solid #fde68a; border-radius: .6rem; padding: .6rem 1rem; }
        .top { display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; }
        button.link { background: none; border: 0; color: var(--brand, #0f766e); text-decoration: underline; cursor: pointer; font: inherit; padding: 0; }
        input, select, textarea { font: inherit; padding: .5rem; border: 1px solid #cbd5e1; border-radius: .4rem; width: 100%; box-sizing: border-box; }
        label { display: grid; gap: .25rem; }
    </style>
</head>
<body>
    @unless (app()->isProduction())
        <div class="demo-banner" role="note">Demo site: fake data only, and no real SMS is sent.</div>
    @endunless
    <header class="site-header">
        <div class="wrap header-inner">
            <a class="brand" href="{{ route('portal.home') }}"><span>{{ $clinicName }}</span></a>
            <nav class="nav" aria-label="Main"><a href="{{ route('home') }}">Clinic website</a></nav>
        </div>
    </header>
    <main class="wrap portal" id="main">
        @if (session('status'))
            <div class="notice" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="form-errors" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        @endif
        {{ $slot }}
    </main>
    <footer class="site-footer"><div class="wrap">© {{ date('Y') }} {{ $clinicName }}</div></footer>
</body>
</html>
