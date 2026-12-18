<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font-family: system-ui, sans-serif; background: #f8fafc; color: #1f2937; }
        main { max-width: 28rem; padding: 2rem; text-align: center; }
        .code { font-size: 3rem; font-weight: 700; color: #0f766e; }
        a { display: inline-block; margin-top: 1rem; padding: .6rem 1.1rem; border-radius: .5rem; background: #0f766e; color: #fff; text-decoration: none; }
        a:focus { outline: 3px solid #99f6e4; outline-offset: 2px; }
    </style>
</head>
<body>
<main>
    <div class="code" aria-hidden="true">{{ $code }}</div>
    <h1>{{ $title }}</h1>
    <p>{{ $text }}</p>
    <a href="{{ url('/today') }}">{{ __('errors.home') }}</a>
</main>
</body>
</html>
