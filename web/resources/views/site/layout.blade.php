{{--
    The public site's frame: the name, Call Assistant, Pricing, Download, Sign in and Get started (the new frame's words,
    site.v2.layout), then the page, then the footer with every company and legal page and the company's name. A page
    that reads in Urdu too says so (@section('languages')): its footer offers English and Urdu, and in Urdu the frame
    turns right to left. Since launch (2.3) in the brand's teal (tokens/, as the new site), with the logo left to right
    in Urdu too and each language named in its own face.
--}}
@php
    $locale = str_replace('_', '-', app()->getLocale());
    $rtl = $locale === 'ur';
    $pricingOn = \App\Support\SitePricing::on(request());
    // A page for a person who is signed in (connecting an app: @section('signed-in-as', $email)) names them in the header,
    // in place of Sign in and Get started. Its @if lines start at the line's start, so every other page renders byte for
    // byte as before (tests/Feature/V2/SiteClassicGoldenTest.php).
    $signedInAs = trim(html_entity_decode($__env->yieldContent('signed-in-as'), ENT_QUOTES | ENT_HTML5));
@endphp
<!doctype html>
<html lang="{{ $locale }}"{!! $rtl ? ' dir="rtl"' : '' !!}>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="{{ \App\Support\SitePages::indexable(request()) ? 'index, follow' : 'noindex, nofollow' }}">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    @include('site.partials.meta')
    <title>@yield('title', \App\Support\Brand::name())</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="alternate icon" href="{{ asset('favicon.ico') }}">
    <style>
        /* The apps' design system (docs/DESIGN_SYSTEM.md): Radix slate, with the brand's teal from tokens/ (the accent roles of
           resources/css/tokens.css: default, soft, text on accent) since launch. */
        :root { --text: #1C2024; --muted: #60646C; --line: #D9D9E0; --bg: #F9F9FB; --card: #FFFFFF; --brand: #0F6E6A; --accent: #0F6E6A; --accent-soft: #E6F2F1; --on-accent: #FFFFFF; }
        @media (prefers-color-scheme: dark) {
            :root { --text: #EDEEF0; --muted: #B0B4BA; --line: #363A3F; --bg: #111113; --card: #18191B; --brand: #3FB8AF; --accent: #3FB8AF; --accent-soft: #0B1F1E; --on-accent: #0B1F1E; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 16px/1.6 Inter, system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", sans-serif; }
        a { color: var(--accent); }
        header.site, main, footer.site { max-width: 960px; margin: 0 auto; padding: 0 16px; }
        header.site { display: flex; flex-wrap: wrap; align-items: center; gap: 12px 20px; padding-top: 20px; padding-bottom: 20px; }
        .brand { display: flex; align-items: center; gap: 7px; font-weight: 600; font-size: 18px; letter-spacing: -0.4px; color: var(--text); text-decoration: none; }
        header.site .brand { margin-inline-end: auto; }
        header.site .header-action { padding: 6px 16px; font-size: 15px; }
        /* On a phone the page's own primary action is enough: the header keeps its links (as the new frame). */
        @media (max-width: 720px) { header.site .header-action { display: none; } }
        nav.site { display: flex; gap: 16px; flex-wrap: wrap; font-size: 15px; }
        nav.site a { color: var(--muted); text-decoration: none; }
        nav.site a:hover, nav.site a:focus-visible, nav.site a[aria-current='page'] { color: var(--text); }
        .button { display: inline-block; padding: 10px 18px; border-radius: 999px; background: var(--brand); color: var(--on-accent); font-weight: 600; text-decoration: none; }
        .button.secondary { background: var(--accent-soft); color: var(--accent); }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 20px; }
        .muted { color: var(--muted); }
        h1 { font-size: clamp(28px, 5vw, 40px); line-height: 1.15; margin: 24px 0 12px; }
        h2 { font-size: 20px; margin: 0 0 8px; }
        .grid { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); }
        code, .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 13px; overflow-wrap: anywhere; }
        footer.site { margin-top: 48px; padding-bottom: 40px; font-size: 14px; color: var(--muted); }
        footer.site a { color: var(--muted); text-decoration: none; }
        footer.site a:hover, footer.site a:focus-visible { color: var(--text); text-decoration: underline; }
        .footer-links { display: flex; gap: 8px 20px; flex-wrap: wrap; padding-top: 24px; border-top: 1px solid var(--line); }
        .footer-end { display: flex; gap: 8px 20px; flex-wrap: wrap; justify-content: space-between; align-items: baseline; margin-top: 16px; }
        .footer-end p { margin: 0; }
        .footer-languages { display: flex; align-items: baseline; gap: 12px; font-size: 12px; line-height: 16px; }
        .footer-languages a[aria-current='true'] { color: var(--text); font-weight: 600; text-decoration: none; }
        /* The switch in the caption pair (tokens/): English in the caption size, Urdu in the Urdu caption's face and size, so "اردو" reads as large as "English" (an English page loads no Urdu face: the computer's own there). */
        .footer-languages a[lang='ur'] { font-family: "EchoLedger Nastaliq", "Noto Nastaliq Urdu", system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; font-size: 14px; line-height: 28px; }
        .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        [hidden] { display: none !important; }
        @media (prefers-reduced-motion: no-preference) { .button { transition: transform 120ms ease; } .button:active { transform: scale(.96); } }
    </style>
@if ($signedInAs !== '')
    <style>
        .header-account { display: inline-flex; align-items: center; gap: 8px; min-width: 0; max-width: 260px; font-size: 14px; color: var(--muted); }
        .header-avatar { display: inline-flex; flex: none; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: 50%; background: var(--accent-soft); color: var(--text); font-size: 13px; font-weight: 600; }
        .header-email { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .header-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; }
    </style>
@endif
    @if ($rtl)
        <style>
            @font-face { font-family: "EchoLedger Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
            html[lang='ur'] body { font-family: "EchoLedger Nastaliq", Inter, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height: 1.95; }
            html[lang='ur'] h1, html[lang='ur'] h2, html[lang='ur'] h3 { line-height: 1.9; letter-spacing: 0; }
            /* The logo is left to right in every language, so its free space is on its left here: it stands at the start of the line, on the right. */
            header.site .brand { margin-inline: auto 0; }
        </style>
    @endif
    @stack('head')
</head>
<body>
<header class="site">
    <a class="brand" href="{{ route('site.home') }}" dir="ltr"><img src="{{ asset('mark.svg') }}" width="24" height="24" alt="">@brand</a>
    <nav class="site" aria-label="{{ __('Site') }}">
        <a href="{{ route('site.interview-coach') }}" @if (request()->routeIs('site.interview-coach')) aria-current="page" @endif>{{ \App\Support\AssistName::site('Call Assistant', 'Interview coach') }}</a>
        @if ($pricingOn)<a href="{{ route('site.pricing') }}" @if (request()->routeIs('site.pricing')) aria-current="page" @endif>{{ __('Pricing') }}</a>@endif
        <a href="{{ route('downloads') }}" @if (request()->routeIs('downloads')) aria-current="page" @endif>{{ __('Download') }}</a>
@if ($signedInAs === '')
        <a href="{{ url('/app') }}">{{ __('Sign in') }}</a>
@endif
    </nav>
@if ($signedInAs !== '')
    <span class="header-account"><span class="header-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($signedInAs, 0, 1)) }}</span><span class="header-sr">{{ __('Signed in as') }} </span><span class="header-email" dir="ltr">{{ $signedInAs }}</span></span>
@else
    <a class="button header-action" href="{{ route('sign-up') }}">{{ __('Get started') }}</a>
@endif
</header>
<main>
    @yield('content')
</main>
<footer class="site">
    <nav class="footer-links" aria-label="{{ __('More about :name', ['name' => \App\Support\Brand::name()]) }}">
        <a href="{{ route('site.interview-coach') }}">{{ \App\Support\AssistName::site('Call Assistant', 'Interview coach') }}</a>
        @if ($pricingOn)<a href="{{ route('site.pricing') }}">{{ __('Pricing') }}</a>@endif
        <a href="{{ route('downloads') }}">{{ __('Download') }}</a>
        <a href="{{ route('site.about') }}">{{ __('About') }}</a>
        <a href="{{ route('site.security') }}">{{ __('Security') }}</a>
        <a href="{{ route('site.contact') }}">{{ __('Contact') }}</a>
        <a href="{{ route('site.refund') }}">{{ __('Refund policy') }}</a>
        <a href="{{ route('legal.terms') }}">{{ __('Terms') }}</a>
        <a href="{{ route('legal.privacy') }}">{{ __('Privacy') }}</a>
        @if (\Illuminate\Support\Facades\Route::has('account.delete'))<a href="{{ route('account.delete') }}">{{ __('Delete your account') }}</a>@endif
    </nav>
    <div class="footer-end">
        <p><bdi>© {{ now()->year }} {{ \App\Support\Company::legalName() }}</bdi></p>
        @hasSection('languages')
            <nav class="footer-languages" aria-label="{{ __('Language') }}">
                @foreach (\App\Http\Middleware\VisitorLanguage::NAMES as $code => $name)
                    <a href="{{ request()->fullUrlWithQuery(['lang' => $code]) }}" lang="{{ $code }}" @if ($code === app()->getLocale()) aria-current="true" @endif>{{ $name }}</a>
                @endforeach
            </nav>
        @endif
    </div>
</footer>
</body>
</html>
