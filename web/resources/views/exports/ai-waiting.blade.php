{{--
    For AI, with screens (since 2.1, AIX-01): the console's page while a large recording's export is made on the queue.
    It looks again every few seconds and then downloads the file; a failure says so.
--}}
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ur' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    @if ($export->status === 'making')
        <meta http-equiv="refresh" content="3">
    @endif
    <title>{{ __('For AI, with screens') }}</title>
    <style>
        body{font:15px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans",sans-serif;color:#111;max-width:560px;margin:72px auto;padding:0 20px}
        h1{font-size:20px;margin:0 0 8px}p{margin:0 0 12px;color:#444}
    </style>
</head>
<body>
    <h1 dir="auto">{{ $title }}</h1>
    @if ($export->status === 'failed')
        <p>{{ __('The export for AI could not be made. Close this tab and try again.') }}</p>
    @else
        <p>{{ __('Preparing the export for AI…') }}</p>
        <p>{{ __('This is a long recording, so it takes a little while. The file downloads here when it is ready.') }}</p>
    @endif
</body>
</html>
