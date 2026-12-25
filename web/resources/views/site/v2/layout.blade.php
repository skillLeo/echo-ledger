{{--
    The v2.0 website's frame (ui_v2.website): the name, Pricing, Download, Sign in and one primary action, then the page,
    then the footer with every company and legal page (since v2.1). The design values from tokens/
    (resources/css/v2/site.css); light and dark follow the system. A page that reads in Urdu too says so
    (@section('languages')): its footer offers both, and in Urdu the frame turns right to left. Since launch (2.3) the
    Call Assistant page uses it for every visitor, also while the rest of the site is classic: Pricing is linked only
    where it shows (SitePricing::on). Since launch the classic site's pages come in it too while it is on (site/frame), with
    their own styles (@stack('head')).
--}}
@php
    $keep = \App\Support\WebsiteV2::keep(request());
    $here = fn (string $route): bool => request()->routeIs($route);
    $locale = str_replace('_', '-', app()->getLocale());
    $pricingOn = \App\Support\SitePricing::on(request());
@endphp
<!doctype html>
<html lang="{{ $locale }}"{!! $locale === 'ur' ? ' dir="rtl"' : '' !!}>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="{{ \App\Support\SitePages::indexable(request()) && $keep === [] ? 'index, follow' : 'noindex, nofollow' }}">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    @include('site.partials.meta')
    <title>@yield('title', \App\Support\Brand::name())</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="alternate icon" href="{{ asset('favicon.ico') }}">
    @vite('resources/css/v2/site.css')
    @if ($locale === 'ur')
        <style>
            @font-face { font-family: "EchoLedger Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
            html[lang='ur'] .s-body { font-family: var(--el-text-urdu-body-font); line-height: var(--el-text-urdu-body-line); }
        </style>
    @else
        {{-- "اردو" in the footer is the only Urdu here: the computer's own Nastaliq where it has one, no file for one word. --}}
        <style>@font-face { font-family: "EchoLedger Nastaliq"; src: local("Noto Nastaliq Urdu"); }</style>
    @endif
    @stack('head')
</head>
<body class="s-body{{ $__env->hasSection('classic') ? ' s-classic' : '' }}">
<a class="s-skip" href="#main">{{ __('Skip to the content') }}</a>
<header class="s-header">
    <div class="s-wrap s-header-row">
        <a class="s-brand" href="{{ route('site.home', $keep) }}">@brand</a>
        <nav class="s-nav" aria-label="{{ __('Site') }}">
            <a href="{{ route('site.interview-coach') }}" @if ($here('site.interview-coach')) aria-current="page" @endif>{{ \App\Support\AssistName::site('Call Assistant', 'Interview coach') }}</a>
            @if ($pricingOn)<a href="{{ route('site.pricing', $keep) }}" @if ($here('site.pricing')) aria-current="page" @endif>{{ __('Pricing') }}</a>@endif
            <a href="{{ route('downloads', $keep) }}" @if ($here('downloads')) aria-current="page" @endif>{{ __('Download') }}</a>
            <a href="{{ url('/app') }}">{{ __('Sign in') }}</a>
        </nav>
        <a class="s-btn s-btn-primary s-header-action" href="{{ route('sign-up') }}">{{ __('Get started') }}</a>
    </div>
</header>
<main id="main" class="s-wrap s-main">
    @yield('content')
</main>
<footer class="s-footer">
    <div class="s-wrap">
        <nav class="s-footer-row" aria-label="{{ __('More about :name', ['name' => \App\Support\Brand::name()]) }}">
            <a href="{{ route('site.interview-coach') }}">{{ \App\Support\AssistName::site('Call Assistant', 'Interview coach') }}</a>
            @if ($pricingOn)<a href="{{ route('site.pricing', $keep) }}">{{ __('Pricing') }}</a>@endif
            <a href="{{ route('downloads', $keep) }}">{{ __('Download') }}</a>
            <a href="{{ route('site.about') }}">{{ __('About') }}</a>
            <a href="{{ route('site.security') }}">{{ __('Security') }}</a>
            <a href="{{ route('site.contact') }}">{{ __('Contact') }}</a>
            <a href="{{ route('site.refund') }}">{{ __('Refund policy') }}</a>
            <a href="{{ route('legal.terms') }}">{{ __('Terms') }}</a>
            <a href="{{ route('legal.privacy') }}">{{ __('Privacy') }}</a>
            @if (\Illuminate\Support\Facades\Route::has('account.delete'))<a href="{{ route('account.delete') }}">{{ __('Delete your account') }}</a>@endif
        </nav>
        <div class="s-footer-end">
            <p class="s-meta"><bdi>© {{ now()->year }} {{ \App\Support\Company::legalName() }}</bdi></p>
            @hasSection('languages')
                <nav class="s-footer-languages" aria-label="{{ __('Language') }}">
                    @foreach (\App\Http\Middleware\VisitorLanguage::NAMES as $code => $name)
                        <a href="{{ request()->fullUrlWithQuery(['lang' => $code]) }}" lang="{{ $code }}" @if ($code === app()->getLocale()) aria-current="true" @endif>{{ $name }}</a>
                    @endforeach
                </nav>
            @endif
        </div>
    </div>
</footer>
</body>
</html>
