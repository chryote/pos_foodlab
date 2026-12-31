<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>@yield('title')</title>
    <style>
        @page { margin: 28px 34px 50px; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #1f2937; }
        h1 { font-size: 17px; margin: 0 0 2px; color: #111827; }
        h2 { font-size: 12px; margin: 16px 0 6px; color: #111827; }
        .muted { color: #6b7280; }
        .brand { border-bottom: 2px solid #2f6feb; padding-bottom: 8px; margin-bottom: 14px; }
        .brand .name { font-size: 15px; font-weight: bold; color: #2f6feb; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #f3f4f6; text-align: left; font-size: 10px; text-transform: uppercase; letter-spacing: .04em; color: #4b5563; }
        th, td { padding: 6px 8px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .num { text-align: right; white-space: nowrap; }
        .kv td { border: 0; padding: 3px 0; }
        .kv td:first-child { width: 34%; color: #6b7280; }
        .total td { font-weight: bold; border-top: 2px solid #111827; border-bottom: 0; font-size: 12px; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 10px; background: #e5e7eb; }
        .badge.ok { background: #dcfce7; color: #166534; }
        .badge.warn { background: #fef3c7; color: #92400e; }
        .sign { margin-top: 38px; width: 100%; }
        .sign td { border: 0; width: 50%; text-align: center; padding-top: 52px; }
        .sign .line { border-top: 1px solid #111827; display: inline-block; min-width: 150px; padding-top: 4px; }
        .foot { position: fixed; bottom: 0; left: 0; right: 0; font-size: 9px; color: #9ca3af; border-top: 1px solid #e5e7eb; padding-top: 6px; }
    </style>
</head>
<body>
    <div class="brand">
        <div class="name">@yield('brand', config('app.name'))</div>
        <div class="muted">@yield('subtitle')</div>
    </div>

    @yield('content')

    <div class="foot">Dokumen dibuat otomatis oleh sistem pada {{ now()->translatedFormat('d F Y H:i') }} WIB oleh {{ auth()->user()?->name ?? 'sistem' }}.</div>
</body>
</html>
