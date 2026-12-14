{{--
    For AI, with screens (since 2.1, AIX-01): the console's page, in its own tab, while a large recording's export is made
    on the queue. It looks again every few seconds; once ready it says so, starts the download and keeps a link to it
    (a fresh one each time, good for 15 minutes). A failure, or an export still being made after 15 minutes, says so.
    Light or dark as the browser is.
--}}
@php($state = $url !== null ? 'ready' : ($export->status === 'failed' ? 'failed' : ($export->slow() ? 'slow' : 'making')))
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ur' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="color-scheme" content="light dark">
    @if ($state === 'ready')
        <meta http-equiv="refresh" content="1;url={{ $url }}">
    @elseif ($state === 'making' || $state === 'slow')
        <meta http-equiv="refresh" content="3">
    @endif
    <title>{{ __('For AI, with screens') }}</title>
    <style>
        :root{color-scheme:light dark;--text:#111827;--muted:#4b5563;--bg:#ffffff;--link:#1d4ed8;--line:#e5e7eb}
        @media (prefers-color-scheme: dark){:root{--text:#f3f4f6;--muted:#9ca3af;--bg:#111318;--link:#93b4ff;--line:#2a2f3a}}
        html{background:var(--bg)}
        body{font:15px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans","Noto Nastaliq Urdu",sans-serif;color:var(--text);background:var(--bg);max-width:560px;margin:72px auto;padding:0 20px}
        h1{font-size:20px;margin:0 0 6px}
        .what{font-size:13px;color:var(--muted);margin:0 0 20px;padding-bottom:14px;border-bottom:1px solid var(--line)}
        p{margin:0 0 12px;color:var(--muted)}
        p.state{color:var(--text);font-weight:600}
        a{color:var(--link)}
    </style>
</head>
<body>
    <h1 dir="auto">{{ $title }}</h1>
    <p class="what">{{ __('For AI, with screens') }} · {{ $export->format === 'ai_pdf' ? 'PDF' : 'ZIP' }}</p>
    @if ($state === 'ready')
        <p class="state" role="status">{{ __('Ready, downloading…') }}</p>
        <p><a href="{{ $url }}">{{ __('Download the file') }}</a></p>
    @elseif ($state === 'failed')
        <p class="state" role="alert">{{ __(\App\Models\AiExport::FAILED) }}</p>
    @elseif ($state === 'slow')
        <p class="state" role="status">{{ __(\App\Models\AiExport::SLOW) }}</p>
    @else
        <p class="state" role="status">{{ __('Preparing the export for AI…') }}</p>
        <p>{{ __('This is a long recording, so it takes a little while. The file downloads here when it is ready.') }}</p>
    @endif
</body>
</html>
