@php
    $home = request()->routeIs('kiosk.*') ? route('kiosk.welcome') : url('/');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="3;url={{ $home }}">
    <title>Page out of date</title>
    <style>
        html, body { height: 100%; margin: 0; }
        body {
            display: flex; align-items: center; justify-content: center;
            background: #0B1220; color: #F6F7F5; text-align: center;
            font-family: system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif;
        }
        main { padding: 24px; max-width: 520px; }
        h1 { font-size: 30px; margin: 0 0 12px; }
        p { font-size: 18px; margin: 0 0 24px; color: rgba(246, 247, 245, 0.75); }
        a {
            display: inline-block; padding: 14px 28px; border-radius: 12px;
            background: #E4A72E; color: #0B1220; font-weight: 700; font-size: 18px; text-decoration: none;
        }
    </style>
</head>
<body>
    <main>
        <h1>This page was out of date</h1>
        <p>Taking you back to the start. Please try again.</p>
        <a href="{{ $home }}">Go back now</a>
    </main>
</body>
</html>