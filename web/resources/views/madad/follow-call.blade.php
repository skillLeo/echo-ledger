{{--
    The page that follows a running call (MC-13, App\Http\Controllers\Madad\FollowCallController). Everything seen here is drawn
    by its script from what the relay sends; this file holds no word of the call, and its title and address name nobody.
--}}
@php
    $locale = app()->getLocale();
    $rtl = \App\Support\Translation\IsolatingTranslator::isRtl($locale);
@endphp
<!doctype html>
<html lang="{{ str_replace('_', '-', $locale) }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="color-scheme" content="light dark">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('Your call') }} · @brand</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <style>
        /* The script's look names this face for Urdu words. The computer app carries it; here it is the website's own file. */
        @font-face { font-family: "EL Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
        /* The page fills the window; its parts scroll by themselves. */
        html, body, #madad-call { block-size: 100%; }
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        .el-wait { display: grid; place-content: center; min-height: 100dvh; margin: 0; padding: 1.5rem; box-sizing: border-box; text-align: center; line-height: 1.6; }
        :lang(ur) .el-wait { font-family: "EL Nastaliq", system-ui, sans-serif; line-height: 2.2; }
    </style>
    @if ($script !== null)
        @vite($script, $built)
    @endif
</head>
<body>
    <div id="madad-call" data-page="{{ json_encode($page, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}">
        <p class="el-wait" role="status">{{ $script !== null ? __('Opening your call…') : __('This page is not ready yet. Follow the call on your computer.') }}</p>
    </div>
    <noscript><p class="el-wait">{{ __('Turn on JavaScript in your browser to follow the call here.') }}</p></noscript>
</body>
</html>
