{{--
    The one error page (#6745). Laravel picks errors/<status>, which passes the status here.

    - It stands on its own: no database, session, Vite manifest or shared props, because it is
      shown when those are what broke, and an unknown address never runs the web middleware.
    - It never prints the exception's message, and every 404 is the same: an old share link, a
      private server, an admin page and a typo can't be told apart.
--}}
@php
    [$title, $text] = match ($status) {
        403 => ["You can't open this page", "Your account doesn't have access to it."],
        404 => ["This page doesn't exist", 'If someone sent you a link to a server, it may have been replaced: ask them for a new one.'],
        419 => ['This page was open for too long', 'Go back, reload the page and try again.'],
        429 => ['Too many tries', 'Wait a minute, then try again.'],
        500 => ['Something went wrong', "That's on our side. Try again in a few minutes."],
        503 => ["We're updating the site", 'Try again in a minute.'],
        default => ["That didn't work", 'Go back and try again.'],
    };
    // The Appearance setting's cookie; it isn't encrypted (bootstrap/app.php).
    $appearance = request()->cookie('appearance');
    $light = 'color-scheme: light; --background: #fff; --foreground: #0a0a0a; --muted: #737373; --button: #171717; --button-text: #fafafa;';
    $dark = 'color-scheme: dark; --background: #0a0a0a; --foreground: #fafafa; --muted: #a1a1a1; --button: #fafafa; --button-text: #171717;';
@endphp
<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ $title }} - {{ config('app.name') }}</title>
        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <style>
            /* The colours of resources/css/app.css. */
            :root { {{ $appearance === 'dark' ? $dark : $light }} }
            @if (! in_array($appearance, ['light', 'dark'], true))
                @media (prefers-color-scheme: dark) { :root { {{ $dark }} } }
            @endif
            * { box-sizing: border-box; margin: 0; }
            body {
                min-height: 100vh;
                display: flex;
                flex-direction: column;
                align-items: center;
                padding: 1.5rem;
                background: var(--background);
                color: var(--foreground);
                font: 1rem/1.5 'Instrument Sans', ui-sans-serif, system-ui, sans-serif;
            }
            header, main { width: 100%; max-width: 36rem; }
            header { display: flex; align-items: center; gap: .5rem; font-weight: 500; }
            header svg { width: 1.5rem; height: 1.5rem; }
            main { margin-top: 4rem; }
            h1 { font-size: 1.5rem; line-height: 2rem; font-weight: 600; letter-spacing: -.025em; }
            p { margin-top: .5rem; color: var(--muted); }
            a {
                display: inline-flex;
                align-items: center;
                min-height: 2.75rem;
                margin-top: 1.5rem;
                padding: 0 1rem;
                border-radius: .5rem;
                background: var(--button);
                color: var(--button-text);
                font-size: .875rem;
                font-weight: 500;
                text-decoration: none;
            }
            a:focus-visible { outline: 3px solid var(--muted); outline-offset: 2px; }
        </style>
    </head>
    <body>
        <header>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 42" aria-hidden="true">
                <path fill="currentColor" d="M20 2 38 12 20 22 2 12Z" />
                <path fill="currentColor" fill-opacity="0.7" d="M2 14.5 19 24v16L2 30.5Z" />
                <path fill="currentColor" fill-opacity="0.45" d="M38 14.5 21 24v16l17-9.5Z" />
            </svg>
            <span>{{ config('app.name') }}</span>
        </header>
        <main>
            <h1>{{ $title }}</h1>
            <p>{{ $text }}</p>
            {{-- _top: Inertia shows an error that answers a click in a frame, and nothing may frame this app. --}}
            <a href="/" target="_top">See the servers</a>
        </main>
    </body>
</html>
