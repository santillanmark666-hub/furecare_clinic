@php
    $branches = \App\Models\Branch::query()->where('active', true)->orderBy('created_at')->get(['id', 'name', 'address', 'phone']);
    $facebook = config('vet.clinic.facebook');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="light" style="color-scheme: light">
    <head>
        @include('partials.head', ['lightOnly' => true])
        <style>
            /* The clinic's red for buttons, links and focus rings on the sign-in pages. */
            :root { --color-accent: #c81e24; --color-accent-content: #a8181d; --color-accent-foreground: #ffffff; }
        </style>
    </head>
    <body class="min-h-screen bg-white antialiased text-zinc-900">
        <div class="grid min-h-svh lg:grid-cols-5">
            {{-- Brand panel: soft and light, red only as an accent (easy on the eyes for staff who sign in many times a day) --}}
            <aside class="relative hidden flex-col justify-between overflow-hidden border-e border-stone-200 bg-gradient-to-b from-[#fdf7f5] to-[#f7eeeb] p-10 text-zinc-800 lg:col-span-2 lg:flex">
                <div class="pointer-events-none absolute inset-x-0 top-0 h-1 bg-[#c81e24]"></div>
                <div class="pointer-events-none absolute -bottom-32 -start-32 size-96 rounded-full bg-[#c81e24]/[0.04]"></div>
                <div class="pointer-events-none absolute -top-24 -end-24 size-72 rounded-full bg-[#c81e24]/[0.05]"></div>
                <a href="{{ route('home') }}" class="relative z-10 flex items-center gap-3">
                    <img src="{{ asset('images/logo-128.png') }}" alt="" class="size-14 rounded-full bg-white shadow-sm ring-1 ring-stone-200">
                    <span class="leading-tight">
                        <span class="block text-2xl font-extrabold tracking-tight text-zinc-900">FUR <span class="text-[#c81e24]">CARE</span></span>
                        <span class="block text-xs font-semibold uppercase tracking-widest text-zinc-500">Veterinary Clinic and Services</span>
                    </span>
                </a>
                <div class="relative z-10 max-w-sm">
                    <h2 class="text-3xl font-bold leading-tight text-zinc-900">Every pet's record, in one safe place.</h2>
                    <p class="mt-3 text-zinc-600">Appointments, vaccines, treatments and billing, easy to find and always up to date.</p>
                </div>
                <div class="relative z-10 space-y-2.5 text-sm">
                    <div class="text-xs font-semibold uppercase tracking-wide text-zinc-500">Our branches</div>
                    @foreach ($branches as $b)
                        <div class="flex items-start gap-3 rounded-xl border border-stone-200 bg-white/80 px-4 py-3 shadow-xs">
                            <span class="mt-0.5 text-[#c81e24]"><flux:icon.map-pin variant="mini" /></span>
                            <div>
                                <div class="font-medium text-zinc-800">{{ $b->address }}</div>
                                @if ($b->phone)<div class="text-zinc-500">{{ \App\Support\PhoneNumber::display($b->phone) }}</div>@endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </aside>

            {{-- Form --}}
            <main class="flex flex-col items-center justify-center p-6 sm:p-10 lg:col-span-3">
                <a href="{{ route('home') }}" class="mb-6 flex flex-col items-center gap-2 lg:hidden">
                    <img src="{{ asset('images/logo-128.png') }}" alt="Furcare Veterinary Clinic and Services" class="size-20 rounded-full shadow">
                    <span class="text-lg font-extrabold tracking-tight">FUR <span class="text-[#c81e24]">CARE</span></span>
                </a>
                <div class="w-full max-w-sm rounded-2xl border border-stone-200 bg-white p-6 shadow-[0_1px_2px_rgb(0_0_0/0.04),0_8px_24px_-12px_rgb(0_0_0/0.08)] sm:p-8">
                    <div class="flex flex-col gap-6">
                        {{ $slot }}
                    </div>
                </div>
                <p class="mt-6 text-center text-xs text-zinc-500">
                    <a href="{{ route('home') }}" class="hover:underline">&larr; Back to the clinic website</a>
                    @if ($facebook) · <a href="{{ $facebook }}" class="hover:underline" rel="noopener" target="_blank">Facebook</a> @endif
                </p>
            </main>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
