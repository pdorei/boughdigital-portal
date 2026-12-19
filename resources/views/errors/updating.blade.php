{{-- Standalone on purpose: no app layout, view composer or database access. --}}
<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>Updating · {{ config('app.name', 'Bough Digital Portal') }}</title>
        <style>
            :root { --green: #8fcf00; --navy: #14232d; --muted: #66717a; --border: #e6e9e3; }
            * { box-sizing: border-box; }
            body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px 16px;
                background: #fafbf8; color: var(--navy); font-family: 'Instrument Sans', ui-sans-serif, system-ui, sans-serif; }
            main { width: min(100%, 460px); border: 1px solid var(--border); border-radius: 8px; background: #fff;
                box-shadow: 0 16px 40px rgba(20, 35, 45, 0.08); padding: 32px 28px; }
            .mark { display: grid; width: 40px; height: 40px; place-items: center; border-radius: 8px;
                background: var(--green); color: var(--navy); font-weight: 900; }
            h1 { margin: 18px 0 8px; font-size: 1.35rem; }
            p { margin: 0 0 20px; color: var(--muted); line-height: 1.55; }
            a { display: inline-block; border-radius: 8px; background: var(--navy); color: #fff; font-weight: 750;
                padding: 10px 16px; text-decoration: none; }
            a:focus-visible { outline: 3px solid rgba(143, 207, 0, 0.5); outline-offset: 2px; }
        </style>
    </head>
    <body>
        <main>
            <div class="mark" aria-hidden="true">B</div>
            <h1>We'll be right back</h1>
            <p>{{ $message }}</p>
            <a href="{{ url()->current() }}">Try again</a>
        </main>
    </body>
</html>
