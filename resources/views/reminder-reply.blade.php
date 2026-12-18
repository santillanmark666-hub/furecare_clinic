@php
    $clinicName = $settings?->clinic_name ?? $branch?->name ?? config('app.name');
    $phone = $settings?->contact_phone ?? $branch?->phone;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ __('reminders.reply.title', ['clinic' => $clinicName]) }}</title>
    <link rel="stylesheet" href="{{ asset('css/landing.css') }}?v=8">
</head>
<body>
    @unless (app()->isProduction())
        <div class="demo-banner" role="note">Demo site: answers here only reach the demo clinic.</div>
    @endunless
    <main class="section">
        <div class="wrap booking">
            <h1>{{ __('reminders.reply.title', ['clinic' => $clinicName]) }}</h1>

            @if ($answered)
                <p class="lead">{{ __('reminders.reply.thanks') }}
                    {{ match ($answered) {
                        'CONFIRMED' => __('reminders.reply.thanks_confirm'),
                        'RESCHEDULE_REQUESTED' => __('reminders.reply.thanks_reschedule'),
                        'DONE_ELSEWHERE' => __('reminders.reply.thanks_done'),
                        default => __('reminders.reply.thanks_stop'),
                    } }}</p>
            @elseif (! $reminder)
                <p class="lead">{{ __('reminders.reply.invalid') }}</p>
            @else
                @php([$item, $date, $time] = $details)
                <p class="lead">
                    @if ($reminder->kind->value === 'APPOINTMENT')
                        {{ __('reminders.reply.appointment', ['pet' => $reminder->pet->name ?? '', 'date' => trim($date.' '.$time)]) }}
                    @else
                        {{ __('reminders.reply.due', ['item' => $item, 'pet' => $reminder->pet->name ?? '', 'date' => $date]) }}
                    @endif
                </p>
                <p>{{ __('reminders.reply.question') }}</p>

                <form method="POST" action="{{ route('reminders.respond', request()->route('token')) }}" class="form">
                    @csrf
                    <button class="btn" name="answer" value="CONFIRMED">{{ __('reminders.reply.confirm') }}</button>
                    <button class="btn btn-ghost" name="answer" value="DONE_ELSEWHERE">{{ __('reminders.reply.done_elsewhere') }}</button>
                </form>

                <form method="POST" action="{{ route('reminders.respond', request()->route('token')) }}" class="form" style="margin-top:1.5rem">
                    @csrf
                    <input type="hidden" name="answer" value="RESCHEDULE_REQUESTED">
                    <label>{{ __('reminders.reply.pick_slot') }}
                        <select name="slot">
                            @foreach ($slots as $slot)
                                <option value="{{ $slot->format('Y-m-d H:i') }}">{{ $slot->format('D j M, g:i A') }}</option>
                            @endforeach
                            <option value="callback">{{ __('reminders.reply.callback') }}</option>
                        </select>
                    </label>
                    @if ($slots === [])<p class="note">{{ __('reminders.reply.no_slots') }}</p>@endif
                    <button class="btn btn-ghost" type="submit">{{ __('reminders.reply.reschedule') }}</button>
                </form>

                <form method="POST" action="{{ route('reminders.respond', request()->route('token')) }}" class="form" style="margin-top:1.5rem"
                      onsubmit="return confirm(@js(__('reminders.reply.stop_confirm')))">
                    @csrf
                    <button class="btn btn-outline btn-small" name="answer" value="OPTED_OUT">{{ __('reminders.reply.stop') }}</button>
                </form>
            @endif

            @if ($phone)
                <p style="margin-top:2rem"><a href="tel:{{ $phone }}">{{ __('reminders.reply.call', ['phone' => \App\Support\PhoneNumber::display($phone)]) }}</a> · {{ $clinicName }}</p>
            @endif
        </div>
    </main>
</body>
</html>
