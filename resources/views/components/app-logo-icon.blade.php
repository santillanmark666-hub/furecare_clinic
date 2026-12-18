{{-- The clinic's round logo. Pass class/size through the attributes. --}}
<img src="{{ asset('images/logo-128.png') }}" alt="" width="64" height="64" {{ $attributes->except('fill') }}>
