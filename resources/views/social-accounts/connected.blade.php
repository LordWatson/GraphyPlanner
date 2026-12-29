@php
    $platform ??= null;
    $cancelled ??= false;
    $name = $platform ?? 'Account';
    $heading = match (true) {
        $connected => "{$name} connected",
        $cancelled => 'Connection cancelled',
        default => $platform ? "We couldn't connect {$platform}" : 'Something went wrong',
    };
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>
    <style nonce="{{ Vite::cspNonce() }}">
        :root { --bg: #F5F2E8; --card: #FBFAF6; --fg: #181723; --muted: #5F5D6B; --primary: #205557; --ok: #276B43; --bad: #B52A1B; }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #181723; --card: #201F2C; --fg: #F5F2E8; --muted: #AEACB5; --primary: #D2E842; --ok: #7FC79A; --bad: #F28576; }
        }
        body {
            font-family: Poppins, system-ui, sans-serif;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            margin: 0;
            padding: 16px;
            box-sizing: border-box;
            background: var(--bg);
            color: var(--fg);
        }
        .card {
            text-align: center;
            max-width: 380px;
            padding: 2rem;
            border-radius: 24px;
            background: var(--card);
            box-shadow: 0 1px 2px rgb(0 0 0 / 0.08);
        }
        .logo { height: 28px; margin-bottom: 1.5rem; }
        .logo.dark { display: none; }
        @media (prefers-color-scheme: dark) { .logo.light { display: none; } .logo.dark { display: inline; } }
        h1 { font-size: 1.25rem; font-weight: 600; letter-spacing: -0.02em; margin: 0 0 0.5rem; }
        h1.ok { color: var(--ok); }
        h1.bad { color: var(--bad); }
        p { color: var(--muted); font-size: 0.9375rem; line-height: 1.5; margin: 0 0 1rem; }
        a, button { color: var(--primary); font: inherit; font-weight: 500; background: none; border: 0; padding: 0; cursor: pointer; text-decoration: underline; }
    </style>
</head>
<body>
    <main class="card">
        <img class="logo light" src="{{ asset('brand/alima_logo_teal.svg') }}" alt="{{ config('app.name') }}">
        <img class="logo dark" src="{{ asset('brand/alima_logo_cream.svg') }}" alt="{{ config('app.name') }}">
        <h1 class="{{ $connected ? 'ok' : ($cancelled ? '' : 'bad') }}">{{ $heading }}</h1>
        <p>
            @if ($connected)
                You're all set. This window will close on its own.
            @elseif ($cancelled)
                Nothing was changed. Close this window and connect again whenever you're ready.
            @elseif ($platform)
                {{ $platform }} didn't approve the connection. Close this window and try again, making sure you're signed in to the right {{ $platform }} account.
            @else
                We couldn't find the account you were connecting. You can close this window and try again from AlimaPlanner.
            @endif
        </p>
        @if ($clientUrl)
            <p><a href="{{ $clientUrl }}">Go back to AlimaPlanner</a></p>
        @endif
        @unless ($connected)
            <button type="button" id="close">Close this window</button>
        @endunless
    </main>
    <script nonce="{{ Vite::cspNonce() }}">
        (function () {
            try {
                if (window.opener) {
                    window.opener.postMessage({ type: 'graphy:social-account-connected', connected: @json($connected) }, window.location.origin);
                }
            } catch (e) {
                // Ignore postMessage failures (e.g. cross-origin opener) — the polling fallback
                // in the opener still picks up the status change once this tab closes.
            }

            var close = document.getElementById('close');

            if (close) {
                // A failure stays on screen so the reason can be read.
                close.addEventListener('click', function () { window.close(); });
            } else {
                setTimeout(function () { window.close(); }, 1200);
            }
        })();
    </script>
</body>
</html>
