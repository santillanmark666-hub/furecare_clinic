<x-portal.layout :title="__('portal.title')">
    <section class="panel">
        <h1>{{ __('portal.title') }}</h1>
        @if (session('sent'))
            <p>{{ __('portal.sent', ['minutes' => \App\Services\Portal\PortalAuth::TTL_MINUTES]) }}</p>
            @if (session('demo_code'))
                <p class="demo" role="note">{{ __('portal.demo_code', ['code' => session('demo_code')]) }}</p>
            @endif
            <form method="POST" action="{{ route('portal.verify') }}" class="form">
                @csrf
                <input type="hidden" name="identifier" value="{{ session('portal_identifier', $identifier) }}">
                <label>{{ __('portal.code') }}
                    <input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required autofocus>
                </label>
                <button class="btn" type="submit">{{ __('portal.sign_in') }}</button>
            </form>
        @else
            <p class="lead">{{ __('portal.login_intro') }}</p>
            <form method="POST" action="{{ route('portal.request') }}" class="form">
                @csrf
                <label>{{ __('portal.identifier') }}
                    <input name="identifier" value="{{ old('identifier') }}" autocomplete="username" required maxlength="120" autofocus>
                </label>
                <button class="btn" type="submit">{{ __('portal.send_code') }}</button>
            </form>
            <p class="muted">{{ __('portal.not_registered') }}</p>
        @endif
    </section>
</x-portal.layout>
